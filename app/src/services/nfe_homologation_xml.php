<?php
declare(strict_types=1);

const NFE_SIGNATURE_NS = 'http://www.w3.org/2000/09/xmldsig#';
const NFE_C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';

/** O piloto cobre venda presencial de um item, sem frete, com pagamento integral à vista em dinheiro. */
function nfeHomologationPayments(array $sale): array
{
    if (count($sale['payments']) !== 1) {
        return [];
    }
    $payment = $sale['payments'][0];
    $amount = (int) round((float) $payment['amount'] * 100);
    if ($payment['method'] !== 'dinheiro' || (int) $payment['installment'] !== 1
        || $payment['paid_at'] !== $sale['sale_date']
        || ($payment['due_date'] && $payment['due_date'] !== $sale['sale_date'])
        || $amount <= 0 || $amount !== (int) round((float) $sale['total'] * 100)) {
        return [];
    }
    return [['indPag' => '0', 'tPag' => '01', 'vPag' => fiscalAmount($amount / 100)]];
}

function nfeHomologationTaxProfile(array $input, array $sale): array
{
    $cst = ['04', '06', '07', '08', '09'];
    $operation = trim((string) ($input['operation'] ?? ''));
    $pis = (string) ($input['pis'] ?? '');
    $cofins = (string) ($input['cofins'] ?? '');
    $gtin = strtoupper(trim((string) ($input['gtin'] ?? '')));
    if (mb_strlen($operation) < 2 || mb_strlen($operation) > 60
        || !in_array($pis, $cst, true) || !in_array($cofins, $cst, true)
        || ($gtin !== 'SEM GTIN' && !preg_match('/^(?:\d{8}|\d{12,14})$/D', $gtin))) {
        sendError('Informe a natureza da operação, os CST de PIS e COFINS sem destaque e o GTIN ou SEM GTIN.');
    }
    if (($input['reviewed'] ?? false) !== true) {
        sendError('Confirme a revisão fiscal do cenário piloto.');
    }

    $rtc = [];
    $mode = $input['rtc_mode'] ?? '';
    if ($mode === 'simples') {
        foreach (['cst' => 3, 'classification' => 6] as $field => $length) {
            $value = (string) ($input[$field] ?? '');
            if (!ctype_digit($value) || strlen($value) !== $length) {
                sendError('Informe o CST e a classificação tributária de IBS/CBS definidos pela contabilidade.');
            }
            $rtc[$field] = $value;
        }
        foreach (['ibs_rate', 'ibs_amount', 'cbs_rate', 'cbs_amount'] as $field) {
            $value = str_replace(',', '.', trim((string) ($input[$field] ?? '')));
            $digits = str_ends_with($field, '_rate') ? 4 : 2;
            if (!preg_match('/^\d{1,11}(?:\.\d{1,' . $digits . '})?$/D', $value)
                || ($digits === 4 && (float) $value > 100)) {
                sendError('Preencha as alíquotas e valores de IBS/CBS conforme o cálculo da contabilidade.');
            }
            $rtc[$field] = number_format((float) $value, $digits, '.', '');
        }
    } elseif ($mode !== 'not_applicable') {
        sendError('Informe se IBS/CBS se aplica à operação na data do teste.');
    }
    return [
        'operation' => $operation, 'pis' => $pis, 'cofins' => $cofins,
        'gtin' => $gtin, 'rtc' => $rtc, 'payments' => nfeHomologationPayments($sale),
    ];
}

function nfeHomologationRtcItem(DOMElement $tax, DOMElement $item, array $rtc, string $amount): void
{
    $group = nfeGroup($tax, 'IBSCBS');
    nfeFields($group, ['CST' => $rtc['cst'], 'cClassTrib' => $rtc['classification']]);
    $simple = nfeGroup($group, 'gTribSN');
    nfeFields(nfeGroup($simple, 'gIBSSN'), ['pIBSSN' => $rtc['ibs_rate'], 'vIBSSN' => $rtc['ibs_amount']]);
    nfeFields(nfeGroup($simple, 'gCBSSN'), ['pCBSSN' => $rtc['cbs_rate'], 'vCBSSN' => $rtc['cbs_amount']]);
    nfeNode($item, 'vItem', $amount);
}

function nfeHomologationRtcTotal(DOMElement $total, array $rtc, string $amount): void
{
    $tax = nfeGroup($total, 'IBSCBSTot');
    nfeNode($tax, 'vBCIBSCBS', '0.00'); // O piloto só usa o grupo do Simples, sem grupo do regime regular.
    nfeFields(nfeGroup($tax, 'gTribSN'), ['vIBSSN' => $rtc['ibs_amount'], 'vCBSSN' => $rtc['cbs_amount']]);
    nfeNode($total, 'vNFTot', $amount);
}

function nfeLoadDocument(string $xml): DOMDocument
{
    $document = new DOMDocument();
    if (stripos($xml, '<!DOCTYPE') !== false || !@$document->loadXML($xml, LIBXML_NONET)) {
        throw new RuntimeException('O XML da NF-e não pôde ser lido.');
    }
    return $document;
}

function nfeSignatureNode(DOMElement $parent, string $name, ?string $value = null): DOMElement
{
    $node = $parent->ownerDocument->createElementNS(NFE_SIGNATURE_NS, $name);
    if ($value !== null) {
        $node->appendChild($parent->ownerDocument->createTextNode($value));
    }
    $parent->appendChild($node);
    return $node;
}

function nfeHomologationSign(string $xml, array $identity): string
{
    $document = nfeLoadDocument($xml);
    $info = $document->getElementsByTagNameNS(NFE_PREVIEW_NS, 'infNFe')->item(0);
    if (!$info instanceof DOMElement || !$document->documentElement instanceof DOMElement) {
        throw new RuntimeException('A NF-e não contém o elemento que deve ser assinado.');
    }
    $signature = nfeSignatureNode($document->documentElement, 'Signature');
    $signedInfo = nfeSignatureNode($signature, 'SignedInfo');
    nfeSignatureNode($signedInfo, 'CanonicalizationMethod')->setAttribute('Algorithm', NFE_C14N);
    nfeSignatureNode($signedInfo, 'SignatureMethod')->setAttribute('Algorithm', NFE_SIGNATURE_NS . 'rsa-sha1');
    $reference = nfeSignatureNode($signedInfo, 'Reference');
    $reference->setAttribute('URI', '#' . $info->getAttribute('Id'));
    $transforms = nfeSignatureNode($reference, 'Transforms');
    foreach ([NFE_SIGNATURE_NS . 'enveloped-signature', NFE_C14N] as $algorithm) {
        nfeSignatureNode($transforms, 'Transform')->setAttribute('Algorithm', $algorithm);
    }
    nfeSignatureNode($reference, 'DigestMethod')->setAttribute('Algorithm', NFE_SIGNATURE_NS . 'sha1');
    $canonicalInfo = $info->C14N();
    $digest = $canonicalInfo === false ? false : base64_encode(sha1($canonicalInfo, true));
    if ($digest === false) {
        throw new RuntimeException('Não foi possível canonicalizar a NF-e.');
    }
    nfeSignatureNode($reference, 'DigestValue', $digest);
    $canonicalSignature = $signedInfo->C14N();
    if ($canonicalSignature === false || !openssl_sign($canonicalSignature, $signed, $identity['pkey'], OPENSSL_ALGO_SHA1)) {
        throw new RuntimeException('Não foi possível assinar o XML da NF-e.');
    }
    nfeSignatureNode($signature, 'SignatureValue', base64_encode($signed));
    $keyInfo = nfeSignatureNode($signature, 'KeyInfo');
    $certificateBody = preg_replace('/-----[^-]+-----|\s+/', '', $identity['cert']);
    nfeSignatureNode(nfeSignatureNode($keyInfo, 'X509Data'), 'X509Certificate', $certificateBody);

    $saved = $document->saveXML();
    $reloaded = nfeLoadDocument($saved);
    $verifiedInfo = $reloaded->getElementsByTagNameNS(NFE_PREVIEW_NS, 'infNFe')->item(0)->C14N();
    $verifiedSignature = $reloaded->getElementsByTagNameNS(NFE_SIGNATURE_NS, 'SignedInfo')->item(0)->C14N();
    if ($verifiedInfo === false || $verifiedSignature === false
        || !hash_equals($digest, base64_encode(sha1($verifiedInfo, true)))
        || openssl_verify($verifiedSignature, $signed, $identity['cert'], OPENSSL_ALGO_SHA1) !== 1) {
        throw new RuntimeException('A assinatura do XML gravado não pôde ser confirmada.');
    }
    return $saved;
}

function nfeHomologationSchemaErrors(string $xml, string $schema = NFE_PREVIEW_XSD): array
{
    $document = nfeLoadDocument($xml);
    $previous = libxml_use_internal_errors(true);
    try {
        libxml_clear_errors();
        if ($document->schemaValidate($schema)) {
            return [];
        }
        return array_values(array_unique(array_map(
            static fn(LibXMLError $error): string => trim($error->message),
            libxml_get_errors(),
        ))) ?: ['Não foi possível validar o XML no esquema da NF-e.'];
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}
