<?php
declare(strict_types=1);

/** Tempo superior ao limite HTTP. Permite recuperar envios interrompidos após a gravação. */
const NFE_HOMOLOGATION_LEASE_SECONDS = 90;

function nfeHomologationDocuments(int $companyId, int $saleId): array
{
    return fetchAllRows(
        'SELECT id, series, number, access_key, status, cstat, reason, protocol, receipt, created_at, updated_at,
                   TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS seconds_since_update
            FROM nfe_homologation_documents WHERE company_id = ? AND sale_id = ? ORDER BY id DESC LIMIT 20',
        [$companyId, $saleId],
    );
}

function nfeReserveHomologationAttempt(int $companyId, int $saleId, array $config, array $input): array
{
    return inTransaction(static function () use ($companyId, $saleId, $config, $input): array {
        if (!fetchValue('SELECT id FROM sales WHERE id = ? AND company_id = ? FOR UPDATE', [$saleId, $companyId])) {
            sendError('Venda não encontrada.', 404);
        }
        $latest = fetchOne(
            'SELECT *, TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age
             FROM nfe_homologation_documents WHERE company_id = ? AND sale_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE',
            [$companyId, $saleId],
        );
        $expected = $input['document_id'] ?? null;
        if ($expected !== null) {
            $expected = validatedInteger($expected);
        }
        if ($expected !== ($latest ? (int) $latest['id'] : null)) {
            sendError('Uma operação já atualizou esta venda. Confira o último documento.', 409, ['code' => 'nfe_homologation_conflict']);
        }
        $action = $input['action'] ?? '';
        $token = bin2hex(random_bytes(16));
        if ($action === 'authorize') {
            if ($latest && $latest['status'] !== 'rejected') {
                sendError('Já existe uma NF-e de homologação para esta venda. Confira a situação da chave.', 409, ['code' => 'nfe_homologation_conflict']);
            }
            // A venda continua bloqueada até gravarmos a chave, o XML e a numeração.
            $company = fetchOne('SELECT * FROM companies WHERE id = ?', [$companyId]);
            $sale = saleDetail($saleId, $companyId);
            $issues = nfeHomologationSaleIssues($company, $sale);
            if ($issues) {
                sendError('Complete os dados da venda piloto.', 422, ['issues' => $issues]);
            }
            $profile = nfeHomologationTaxProfile($input, $sale);
            $series = $config['series'];
            executeQuery(
                'INSERT INTO nfe_homologation_sequences (company_id, series, next_number) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE next_number = next_number',
                [$companyId, $series, $config['first_number']],
            );
            $number = (int) fetchValue(
                'SELECT next_number FROM nfe_homologation_sequences WHERE company_id = ? AND series = ? FOR UPDATE',
                [$companyId, $series],
            );
            if ($number > 999999999) {
                sendError('A numeração disponível nesta série terminou.', 409);
            }
            $snapshot = fiscalSnapshot($sale, $company);
            $xml = nfeBuildXml($snapshot, $series, $number, null, $profile);
            if (substr($xml['key'], 6, 14) !== $config['cnpj'] || $config['uf'] !== strtoupper((string) $company['state'])) {
                sendError('O cadastro da ótica mudou. Confira novamente o emitente e o certificado.', 409);
            }
            $signed = nfeHomologationSign($xml['xml'], $config['identity']);
            $errors = nfeHomologationSchemaErrors($signed, $config['schema']);
            if ($errors) {
                sendError('O XML assinado não passou no esquema da NF-e.', 422, ['schema_errors' => array_slice($errors, 0, 8)]);
            }
            $id = insertRow('nfe_homologation_documents', [
                'company_id' => $companyId, 'sale_id' => $saleId, 'series' => $series, 'number' => $number,
                'access_key' => $xml['key'], 'issuer_uf' => $config['uf'], 'signed_xml' => $signed,
                'status' => 'sending', 'created_by' => Context::userId(), 'response_history' => '[]',
                'operation_token' => $token,
            ]);
            executeQuery(
                'UPDATE nfe_homologation_sequences SET next_number = ? WHERE company_id = ? AND series = ?',
                [$number + 1, $companyId, $series],
            );
            return ['authorize', fetchOne('SELECT * FROM nfe_homologation_documents WHERE id = ?', [$id])];
        }

        if (!$latest || !in_array($latest['status'], ['pending', 'sending', 'not_found'], true)) {
            sendError('Não há uma NF-e pendente para esta operação.', 409);
        }
        if ($latest['issuer_uf'] !== $config['uf'] || substr($latest['access_key'], 6, 14) !== $config['cnpj']) {
            sendError('Use a UF e o CNPJ originais desta NF-e para consultar ou reenviar.', 409);
        }
        if ($latest['status'] === 'sending' && (int) $latest['age'] < NFE_HOMOLOGATION_LEASE_SECONDS) {
            sendError('Já há uma operação em andamento. Consulte após 90 segundos se o retorno não aparecer.', 409);
        }
        if ($action === 'resend') {
            if ($latest['status'] !== 'not_found') {
                sendError('Consulte a chave e aguarde a confirmação de que ela não consta na SEFAZ.', 409);
            }
            $service = 'authorize';
        } else {
            if ((int) $latest['age'] < 5) {
                sendError('Aguarde alguns segundos para consultar novamente.', 409);
            }
            $service = $latest['receipt'] ? 'receipt' : 'consult';
        }
        $sendTime = $service === 'authorize' ? ', last_sent_at = NOW(), receipt = NULL' : '';
        executeQuery(
            "UPDATE nfe_homologation_documents SET status = 'sending', operation_token = ?, updated_at = NOW(){$sendTime}
              WHERE id = ? AND company_id = ?",
            [$token, $latest['id'], $companyId],
        );
        $latest = fetchOne('SELECT * FROM nfe_homologation_documents WHERE id = ? AND company_id = ?', [$latest['id'], $companyId]);
        return [$service, $latest];
    });
}

/** O XML é persistido antes da rede, e o retorno é gravado antes de liberar o documento. */
function nfeRunHomologation(int $companyId, int $saleId, array $config, array $input, ?callable $transport = null): array
{
    [$service, $note] = nfeReserveHomologationAttempt($companyId, $saleId, $config, $input);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    auditLog('nfe_homologation_request', 'sale', $saleId, 'NF-e em homologação: ' . $service, ['document_id' => $note['id']]);
    $transport ??= nfeCallSefaz(...);
    try {
        $result = $transport($service, $note, $config['identity']);
    } catch (Throwable $error) {
        // Mantém a chave mesmo quando a tentativa retorna sem resposta confirmada.
        $result = ['status' => 'pending', 'reason' => 'Retorno não confirmado. Consulte a chave antes de reenviar.'];
    }
    $history = decodeJsonColumn($note['response_history'], []);
    // Se já houve duplicidade por numeração, ausência desta chave não libera novo envio.
    if ($result['status'] === 'not_found' && !$history) {
        $result['status'] = 'pending';
        $result['reason'] = 'Chave ainda não localizada. Consulte novamente.';
    }
    foreach ($history as $event) {
        if ($result['status'] === 'not_found' && in_array($event['cstat'], ['204', '539'], true)) {
            $result['status'] = 'pending';
            $result['reason'] = 'A SEFAZ sinalizou duplicidade. Confira a numeração com a autorizadora antes de continuar.';
        }
    }
    if ($result['status'] === 'not_found' && time() - strtotime($note['last_sent_at']) < NFE_HOMOLOGATION_LEASE_SECONDS) {
        $result['status'] = 'pending';
        $result['reason'] = 'Chave ainda não localizada. Consulte novamente após 90 segundos do último envio.';
    }
    $receipt = $result['receipt'] ?? $note['receipt'];
    if ($service === 'receipt' && ($result['cstat'] ?? '') === '106') {
        $receipt = null; // Recibo indisponível. A próxima consulta usa a chave.
    }
    $reason = mb_substr((string) $result['reason'], 0, 500);
    $history[] = [
        'service' => $service, 'status' => $result['status'], 'cstat' => $result['cstat'] ?? null,
        'reason' => $reason, 'at' => date(DATE_ATOM), 'user_id' => Context::userId(),
    ];
    $updated = executeQuery(
        'UPDATE nfe_homologation_documents SET status = ?, cstat = ?, reason = ?, receipt = ?, protocol = ?,
                response_xml = ?, authorized_xml = ?, response_history = ?, updated_at = NOW()
          WHERE id = ? AND company_id = ? AND operation_token = ?',
        [$result['status'], $result['cstat'] ?? null, $reason, $receipt, $result['protocol'] ?? null,
            $result['response_xml'] ?? $note['response_xml'], $result['authorized_xml'] ?? null,
            jsonColumn($history), $note['id'], $companyId, $note['operation_token']],
    );
    if ($updated->rowCount() === 1) {
        auditLog('nfe_homologation_result', 'sale', $saleId, 'Retorno de homologação: ' . $result['status'], [
            'document_id' => $note['id'], 'cstat' => $result['cstat'] ?? null,
        ]);
    }
    return nfeHomologationDocuments($companyId, $saleId)[0];
}
