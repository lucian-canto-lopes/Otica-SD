<?php
declare(strict_types=1);

// Use somente o banco descartável descrito em docs/homologacao.md.
require '/var/www/src/bootstrap.php';

function verifyLocalNfe(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function localNfeSoap(string $element, string $contents, string $environment = '2'): string
{
    return '<soap:Envelope xmlns:soap="' . NFE_SOAP_NS . '"><soap:Body><nfeResultMsg>'
        . '<' . $element . ' xmlns="' . NFE_PREVIEW_NS . '" versao="4.00"><tpAmb>' . $environment . '</tpAmb>'
        . $contents . '</' . $element . '></nfeResultMsg></soap:Body></soap:Envelope>';
}

$issuerCnpj = '12345678000195';
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$csr = openssl_csr_new(['commonName' => 'Fixture Ocular'], $key, ['digest_alg' => 'sha256']);
$x509 = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
openssl_x509_export($x509, $certificate);
openssl_pkey_export($key, $privateKey);
$identity = ['cert' => $certificate, 'pkey' => $privateKey];

$address = ['address' => 'Rua de Teste', 'number' => '10', 'neighborhood' => 'Centro', 'city' => 'Santarem', 'state' => 'PA', 'zip' => '68005000', 'fiscal_city_code' => '1506807'];
$company = insertRow('companies', [...$address, 'name' => 'Ocular NF-e teste local', 'document' => $issuerCnpj, 'fiscal_ie' => '150000001', 'fiscal_crt' => '1']);
$customer = insertRow('clients', [...$address, 'company_id' => $company, 'name' => 'Pessoa de teste', 'cpf' => '52998224725']);
$actor = fetchOne('SELECT id, name, is_superadmin FROM users WHERE is_superadmin = 1 LIMIT 1');
Context::$user = $actor;
Context::$company = fetchOne('SELECT * FROM companies WHERE id = ?', [$company]);
Context::$role = 'owner';
$config = ['identity' => $identity, 'series' => 123, 'first_number' => 10, 'schema' => NFE_PREVIEW_XSD, 'cnpj' => $issuerCnpj, 'uf' => 'PA'];
$input = [
    'action' => 'authorize', 'operation' => 'Venda presencial de mercadoria', 'gtin' => 'SEM GTIN',
    'pis' => '08', 'cofins' => '09', 'reviewed' => true, 'rtc_mode' => 'simples',
    'cst' => '000', 'classification' => '000001', 'ibs_rate' => '0.10', 'ibs_amount' => '0.09',
    'cbs_rate' => '0.90', 'cbs_amount' => '0.81',
];

try {
    $sale = insertRow('sales', [
        'company_id' => $company, 'client_id' => $customer, 'number' => 1, 'sale_date' => date('Y-m-d'),
        'subtotal' => 100, 'discount' => 10, 'total' => 90, 'paid' => 90,
    ]);
    insertRow('sale_items', [
        'company_id' => $company, 'sale_id' => $sale, 'description' => 'Armacao de teste', 'quantity' => 1,
        'unit_price' => 100, 'total' => 100, 'fiscal_ncm' => '90031100', 'fiscal_cfop' => '5102',
        'fiscal_origin' => '0', 'fiscal_tax_situation' => '102',
    ]);
    insertRow('sale_payments', [
        'company_id' => $company, 'sale_id' => $sale, 'method' => 'dinheiro', 'amount' => 90, 'paid_at' => date('Y-m-d'),
    ]);
    $laterPayment = saleDetail($sale, $company);
    $laterPayment['payments'][0]['paid_at'] = date('Y-m-d', strtotime('+1 day'));
    verifyLocalNfe(nfeHomologationPayments($laterPayment) === [], 'Pagamento em data diferente não pode virar pagamento à vista.');
    $firstXml = null;
    $firstKey = null;
    $verifiedXml = false;
    $lostConnection = static function (string $action, array $note) use (&$firstXml, &$firstKey, &$verifiedXml): array {
        verifyLocalNfe($action === 'authorize', 'Primeiro pedido precisa solicitar autorização.');
        $firstXml = $note['signed_xml'];
        $firstKey = $note['access_key'];
        $doc = nfeLoadDocument($firstXml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('nfe', NFE_PREVIEW_NS);
        $xp->registerNamespace('ds', NFE_SIGNATURE_NS);
        verifyLocalNfe($xp->evaluate('string(//nfe:tPag)') === '01' && $xp->evaluate('string(//nfe:vPag)') === '90.00', 'Pagamento deve vir da venda.');
        verifyLocalNfe($xp->evaluate('string(//nfe:PISNT/nfe:CST)') === '08' && $xp->evaluate('string(//nfe:COFINSNT/nfe:CST)') === '09', 'Tributos devem vir da revisão fiscal.');
        verifyLocalNfe($xp->evaluate('string(//nfe:IBSCBSTot/nfe:gTribSN/nfe:vCBSSN)') === '0.81', 'Total do Simples deve vir da revisão fiscal.');
        $signed = $xp->query('//ds:SignedInfo')->item(0);
        $signature = base64_decode($xp->evaluate('string(//ds:SignatureValue)'), true);
        $cert = "-----BEGIN CERTIFICATE-----\n" . chunk_split($xp->evaluate('string(//ds:X509Certificate)'), 64, "\n") . "-----END CERTIFICATE-----\n";
        verifyLocalNfe(openssl_verify($signed->C14N(), $signature, $cert, OPENSSL_ALGO_SHA1) === 1, 'Assinatura inválida.');
        $envelope = nfeLoadDocument(nfeSefazEnvelope('authorize', $note));
        $inside = $envelope->getElementsByTagNameNS(NFE_SIGNATURE_NS, 'SignedInfo')->item(0);
        verifyLocalNfe($inside->C14N() === $signed->C14N(), 'O envelope SOAP altera a assinatura.');
        verifyLocalNfe($envelope->getElementsByTagNameNS(NFE_PREVIEW_NS, 'infNFe')->item(0)->C14N()
            === $xp->query('//nfe:infNFe')->item(0)->C14N(), 'O envelope SOAP altera o resumo do corpo.');
        $errors = nfeHomologationSchemaErrors($firstXml);
        verifyLocalNfe(!$errors, 'XSD: ' . implode('; ', $errors));
        verifyLocalNfe(str_contains(nfeSefazPayload($action, $note), '<indSinc>1</indSinc>'), 'Lote deve solicitar processamento síncrono.');
        $verifiedXml = true;
        throw new RuntimeException('Resposta perdida no teste.');
    };
    $first = nfeRunHomologation($company, $sale, $config, $input, $lostConnection);
    verifyLocalNfe($first['status'] === 'pending' && $firstKey !== null && $verifiedXml, 'Confira a assinatura, o XML e a recuperação após o timeout.');
    // Executa em outro processo porque sendError termina o processo da requisição.
    $child = 'require "/var/www/src/bootstrap.php"; nfeReserveHomologationAttempt(' . $company . ', ' . $sale . ', [], ["action"=>"authorize"]);';
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child), $output);
    verifyLocalNfe((json_decode(implode('', $output), true)['code'] ?? '') === 'nfe_homologation_conflict', 'Uma requisição repetida precisa ser recusada.');
    verifyLocalNfe(count(nfeHomologationDocuments($company, $sale)) === 1, 'Segunda requisição criou documento duplicado.');

    executeQuery('UPDATE nfe_homologation_documents SET last_sent_at = DATE_SUB(NOW(), INTERVAL 100 SECOND), updated_at = DATE_SUB(NOW(), INTERVAL 10 SECOND) WHERE id = ?', [$first['id']]);
    $missing = nfeRunHomologation($company, $sale, $config, ['action' => 'consult', 'document_id' => $first['id']],
        static function (string $action, array $note): array {
            verifyLocalNfe($action === 'consult', 'Após perda de resposta, deve consultar pela chave.');
            return nfeSefazResult(localNfeSoap('retConsSitNFe', '<cStat>217</cStat><xMotivo>Chave não encontrada</xMotivo>'),
                $action, 'retConsSitNFe', $note);
        },
    );
    verifyLocalNfe($missing['status'] === 'not_found', 'Consulta 217 deve permitir o reenvio do mesmo documento.');

    $ret = nfeRunHomologation($company, $sale, $config, ['action' => 'resend', 'document_id' => $first['id']],
        static function (string $action, array $note) use ($firstKey, $firstXml): array {
            verifyLocalNfe($action === 'authorize' && $note['access_key'] === $firstKey && $note['signed_xml'] === $firstXml, 'Reenvio precisa reutilizar chave e bytes do XML.');
            $digest = nfeLoadDocument($firstXml)->getElementsByTagNameNS(NFE_SIGNATURE_NS, 'DigestValue')->item(0)->textContent;
            $contents = '<cStat>104</cStat><protNFe versao="4.00"><infProt><tpAmb>2</tpAmb><chNFe>' . $firstKey
                . '</chNFe><nProt>315260000000001</nProt><digVal>' . $digest
                . '</digVal><cStat>100</cStat><xMotivo>Autorizado</xMotivo></infProt></protNFe>';
            $wrong = nfeSefazResult(localNfeSoap('retEnviNFe', $contents, '1'), $action, 'retEnviNFe', $note);
            verifyLocalNfe($wrong['status'] === 'pending', 'Retorno de produção deve ser ignorado.');
            return nfeSefazResult(localNfeSoap('retEnviNFe', $contents), $action, 'retEnviNFe', $note);
        },
    );
    verifyLocalNfe($ret['id'] === $first['id'] && $ret['status'] === 'authorized' && $ret['protocol'] === '315260000000001', 'Protocolo não gravado na tentativa original.');
    $saved = fetchOne('SELECT authorized_xml, response_history FROM nfe_homologation_documents WHERE id = ?', [$ret['id']]);
    verifyLocalNfe(nfeLoadDocument($saved['authorized_xml'])->documentElement->localName === 'nfeProc', 'XML com protocolo não foi salvo.');
    verifyLocalNfe(count(decodeJsonColumn($saved['response_history'], [])) === 3, 'Histórico incompleto.');
    verifyLocalNfe((int) fetchValue('SELECT next_number FROM nfe_homologation_sequences WHERE company_id = ? AND series = ?', [$company, 123]) === 11, 'Reenvio consumiu nova numeração.');
    $closed = str_replace('[], ["action"=>"authorize"]', '[], ["action"=>"authorize","document_id"=>' . (int) $ret['id'] . ']', $child);
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($closed), $closedOutput);
    verifyLocalNfe((json_decode(implode('', $closedOutput), true)['code'] ?? '') === 'nfe_homologation_conflict', 'Uma NF-e autorizada deve impedir outro envio para a venda.');
    echo "OK: XML assinado, XSD, consulta, reenvio com a mesma chave, protocolo, histórico e bloqueio de duplicidade.\n";
} finally {
    foreach (['nfe_homologation_documents', 'nfe_homologation_sequences', 'sales', 'audit_logs', 'clients'] as $table) {
        executeQuery("DELETE FROM {$table} WHERE company_id = ?", [$company]);
    }
    executeQuery('DELETE FROM companies WHERE id = ?', [$company]);
}
