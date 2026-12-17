<?php
declare(strict_types=1);

const NFE_SOAP_NS = 'http://www.w3.org/2003/05/soap-envelope';
const NFE_SEFAZ_SERVICES = [
    'authorize' => ['NfeAutorizacao/NFeAutorizacao4.asmx', 'NFeAutorizacao4', 'nfeAutorizacaoLote', 'retEnviNFe'],
    'receipt' => ['NfeRetAutorizacao/NFeRetAutorizacao4.asmx', 'NFeRetAutorizacao4', 'nfeRetAutorizacaoLote', 'retConsReciNFe'],
    'consult' => ['NfeConsulta/NfeConsulta4.asmx', 'NFeConsultaProtocolo4', 'nfeConsultaNF', 'retConsSitNFe'],
];

function nfeElementXml(string $xml): string
{
    $root = nfeLoadDocument($xml)->documentElement;
    return $root->ownerDocument->saveXML($root);
}

function nfeSefazPayload(string $action, array $note): string
{
    $ns = NFE_PREVIEW_NS;
    if ($action === 'authorize') {
        $lote = str_pad((string) $note['id'], 15, '0', STR_PAD_LEFT);
        return '<enviNFe xmlns="' . $ns . '" versao="4.00"><idLote>' . $lote . '</idLote><indSinc>1</indSinc>'
            . nfeElementXml($note['signed_xml']) . '</enviNFe>';
    }
    if ($action === 'receipt') {
        if (!preg_match('/^\d{15}$/D', (string) $note['receipt'])) {
            throw new RuntimeException('Recibo inválido.');
        }
        return '<consReciNFe xmlns="' . $ns . '" versao="4.00"><tpAmb>2</tpAmb><nRec>'
            . $note['receipt'] . '</nRec></consReciNFe>';
    }
    if (!preg_match('/^[A-Z0-9]{44}$/D', $note['access_key'])) {
        throw new RuntimeException('Chave da NF-e inválida.');
    }
    return '<consSitNFe xmlns="' . $ns . '" versao="4.00"><tpAmb>2</tpAmb><xServ>CONSULTAR</xServ><chNFe>'
        . $note['access_key'] . '</chNFe></consSitNFe>';
}

function nfeSefazEnvelope(string $action, array $note): string
{
    [, $wsdl] = NFE_SEFAZ_SERVICES[$action];
    $serviceNs = NFE_PREVIEW_NS . '/wsdl/' . $wsdl;
    // O namespace padrão é substituído em cada nível: prefixos herdados afetariam a assinatura C14N.
    return '<?xml version="1.0" encoding="UTF-8"?><Envelope xmlns="' . NFE_SOAP_NS . '">'
        . '<Body><nfeDadosMsg xmlns="' . $serviceNs . '">' . nfeSefazPayload($action, $note)
        . '</nfeDadosMsg></Body></Envelope>';
}

/** Único cliente de rede da NF-e. Destino fixo em homologação e autenticação mútua TLS. */
function nfeCallSefaz(string $action, array $note, array $identity): array
{
    [$path, $wsdl, $operation, $resultName] = NFE_SEFAZ_SERVICES[$action];
    $serviceNs = NFE_PREVIEW_NS . '/wsdl/' . $wsdl;
    $body = nfeSefazEnvelope($action, $note);
    $curl = curl_init(NFE_SVRS_HOMOLOGATION . $path);
    $response = '';
    curl_setopt_array($curl, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/soap+xml; charset=utf-8; action="' . $serviceNs . '/' . $operation . '"'],
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 22, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2, CURLOPT_SSLKEYTYPE => 'PEM', CURLOPT_SSLCERTTYPE => 'PEM',
        CURLOPT_SSLCERT_BLOB => $identity['cert'] . "\n" . implode("\n", $identity['extracerts'] ?? []),
        CURLOPT_SSLKEY_BLOB => $identity['pkey'],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
            if (strlen($response) + strlen($chunk) > 512 * 1024) {
                return 0;
            }
            $response .= $chunk;
            return strlen($chunk);
        },
    ]);
    try {
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    } finally {
        curl_close($curl);
    }
    if ($ok !== true || $status < 200 || $status >= 300) {
        $hint = $status >= 400 ? " (HTTP {$status})" : '';
        return ['status' => 'pending', 'reason' => 'Sem confirmação da SVRS' . $hint . '. Consulte a chave antes de reenviar.'];
    }
    return nfeSefazResult($response, $action, $resultName, $note);
}

/** Aceita somente o retorno do serviço esperado e um protocolo para a mesma chave e ambiente. */
function nfeSefazResult(string $response, string $action, string $resultName, array $note): array
{
    $unknown = ['status' => 'pending', 'reason' => 'Retorno da SVRS não confirmado. Consulte a chave.'];
    try {
        $doc = nfeLoadDocument($response);
    } catch (RuntimeException) {
        return $unknown;
    }
    $xpath = new DOMXPath($doc);
    $xpath->registerNamespace('soap', NFE_SOAP_NS);
    $xpath->registerNamespace('nfe', NFE_PREVIEW_NS);
    $result = $xpath->query("/soap:Envelope/soap:Body/*[local-name()='nfeResultMsg']/nfe:{$resultName}")->item(0);
    if (!$result instanceof DOMElement) {
        return $unknown;
    }
    $value = static fn(DOMElement $element, string $name): string => trim($xpath->evaluate("string(nfe:{$name})", $element));
    if ($value($result, 'tpAmb') !== '2') {
        return $unknown;
    }
    $code = $value($result, 'cStat');
    if (!preg_match('/^\d{3}$/D', $code)) {
        return $unknown;
    }
    $data = [
        'status' => 'pending', 'cstat' => $code, 'reason' => $value($result, 'xMotivo'),
        'response_xml' => $response,
    ];
    $protocol = $xpath->query('nfe:protNFe', $result)->item(0);
    if ($protocol instanceof DOMElement) {
        $info = $xpath->query('nfe:infProt', $protocol)->item(0);
        if (!$info instanceof DOMElement || $value($info, 'tpAmb') !== '2'
            || $value($info, 'chNFe') !== $note['access_key']) {
            return $unknown;
        }
        $code = $value($info, 'cStat');
        if (!preg_match('/^\d{3}$/D', $code)) {
            return $unknown;
        }
        $data['cstat'] = $code;
        $data['reason'] = $value($info, 'xMotivo');
        if (in_array($code, ['100', '150'], true)) {
            $number = $value($info, 'nProt');
            $signed = nfeLoadDocument($note['signed_xml']);
            $digest = $signed->getElementsByTagNameNS(NFE_SIGNATURE_NS, 'DigestValue')->item(0)?->textContent ?? '';
            if (!preg_match('/^\d{15,17}$/D', $number) || $digest === '' || !hash_equals($digest, $value($info, 'digVal'))) {
                return $unknown;
            }
            $data['status'] = 'authorized';
            $data['protocol'] = $number;
            $protocolDoc = new DOMDocument();
            $protocolDoc->appendChild($protocolDoc->importNode($protocol, true));
            $data['authorized_xml'] = '<?xml version="1.0" encoding="UTF-8"?><nfeProc xmlns="' . NFE_PREVIEW_NS
                . '" versao="4.00">' . nfeElementXml($note['signed_xml'])
                . $protocolDoc->saveXML($protocolDoc->documentElement) . '</nfeProc>';
        } elseif ($code === '110' || in_array($code, ['301', '302', '303'], true)) {
            $data['status'] = 'denied';
        } elseif ($action !== 'consult' && (int) $code >= 200 && !in_array($code, ['204', '217', '218', '539', '656', '999'], true)) {
            $data['status'] = 'rejected';
        }
    } elseif ($action === 'authorize' && $code === '103') {
        $receipt = trim($xpath->evaluate('string(nfe:infRec/nfe:nRec)', $result));
        if (preg_match('/^\d{15}$/D', $receipt)) {
            $data['receipt'] = $receipt;
        }
    } elseif ($action === 'consult' && $code === '217') {
        $data['status'] = 'not_found';
    } elseif ($action === 'authorize' && in_array($code, ['203', '215', '225', '226', '242', '280', '281', '282', '283', '284', '286', '297', '298'], true)) {
        $data['status'] = 'rejected';
    }
    return $data;
}
