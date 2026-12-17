<?php
declare(strict_types=1);

const NFE_SVRS_UFS = [
    'AC' => '12', 'AL' => '27', 'AP' => '16', 'CE' => '23', 'DF' => '53', 'ES' => '32',
    'PA' => '15', 'PB' => '25', 'PI' => '22', 'RJ' => '33', 'RN' => '24', 'RO' => '11',
    'RR' => '14', 'SC' => '42', 'SE' => '28', 'TO' => '17',
];
const NFE_SVRS_HOMOLOGATION = 'https://nfe-homologacao.svrs.rs.gov.br/ws/';

function nfeHomologationIssue(array &$issues, string $code, string $message, ?string $href = null): void
{
    $issues[] = ['code' => $code, 'message' => $message, 'href' => $href];
}

function nfePrivatePath(string $variable, array &$issues): ?string
{
    $configuredPath = trim((string) getenv($variable));
    if ($configuredPath === '') {
        return null;
    }
    $path = realpath($configuredPath);
    if ($path === false || !str_starts_with($path, '/run/secrets/') || !is_file($path) || !is_readable($path)) {
        nfeHomologationIssue($issues, 'secret_unavailable', 'Um arquivo privado de homologação está inacessível.');
        return null;
    }
    return $path;
}

/** Lê a identidade do otherName ICP-Brasil (OID 2.16.76.1.3.3). */
function nfeCertificateIdentity(array $parsed, string $certificate = ''): ?string
{
    $alternative = (string) ($parsed['extensions']['subjectAltName'] ?? '');
    $pattern = '/(?:2\.16\.76\.1\.3\.3|CNPJ)\s*::?\s*([A-Z0-9]{12}\d{2})(?![A-Z0-9])/i';
    if (preg_match($pattern, $alternative, $match)) {
        return strtoupper($match[1]);
    }
    // Algumas versões do OpenSSL exibem otherName como <unsupported>.
    // A codificação DER associa diretamente o OID do CNPJ ao texto de 14 caracteres.
    $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $certificate), true);
    if ($der !== false && preg_match('/\x06\x05\x60\x4c\x01\x03\x03\xa0\x10[\x04\x0c\x13\x16]\x0e([A-Z0-9]{12}\d{2})/i', $der, $match)) {
        return strtoupper($match[1]);
    }
    return null;
}

/** Valida a cadeia para autenticação de cliente usando somente as raízes indicadas pelo operador. */
function nfeTrustedCertificate(array $identity, string $roots): bool
{
    $intermediates = $identity['extracerts'] ?? [];
    if (!$intermediates) {
        return @openssl_x509_checkpurpose($identity['cert'], X509_PURPOSE_SSL_CLIENT, [$roots]) === true;
    }
    $file = tempnam(sys_get_temp_dir(), 'nfe-chain-');
    if ($file === false) {
        return false;
    }
    try {
        return file_put_contents($file, implode("\n", $intermediates)) !== false
            && @openssl_x509_checkpurpose($identity['cert'], X509_PURPOSE_SSL_CLIENT, [$roots], $file) === true;
    } finally {
        unlink($file);
    }
}

function nfeHomologationCertificate(array $company, array &$issues, array &$summary): ?array
{
    if ((string) getenv('NFE_HOMOLOGATION_COMPANY_ID') !== (string) $company['id']) {
        nfeHomologationIssue($issues, 'company_binding', 'Vincule a instalação de homologação a esta ótica.');
        return null;
    }
    $pfx = nfePrivatePath('NFE_HOMOLOGATION_PFX_PATH', $issues);
    $passwordFile = nfePrivatePath('NFE_HOMOLOGATION_PASSWORD_FILE', $issues);
    $roots = nfePrivatePath('NFE_HOMOLOGATION_ICP_ROOTS_FILE', $issues);
    if (!$pfx || !$passwordFile || !$roots) {
        nfeHomologationIssue($issues, 'certificate_missing', 'Configure o A1, sua senha e as raízes ICP-Brasil em arquivos privados.');
        return null;
    }
    $bundle = @file_get_contents($pfx);
    $password = @file_get_contents($passwordFile);
    $identity = [];
    if ($bundle === false || $password === false
        || !@openssl_pkcs12_read($bundle, $identity, rtrim($password, "\r\n"))
        || empty($identity['cert']) || empty($identity['pkey'])
        || !openssl_x509_check_private_key($identity['cert'], $identity['pkey'])) {
        nfeHomologationIssue($issues, 'certificate_invalid', 'Não foi possível abrir o A1 ou validar sua chave privada.');
        return null;
    }
    $parsed = openssl_x509_parse($identity['cert']);
    $key = openssl_pkey_get_private($identity['pkey']);
    if (!is_array($parsed) || !$key || (openssl_pkey_get_details($key)['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
        nfeHomologationIssue($issues, 'certificate_format', 'Use um certificado A1 ICP-Brasil com chave RSA.');
        return null;
    }
    $summary['configured'] = true;
    $summary['valid_until'] = date('Y-m-d', (int) ($parsed['validTo_time_t'] ?? 0));
    if ((int) ($parsed['validFrom_time_t'] ?? PHP_INT_MAX) > time() || (int) ($parsed['validTo_time_t'] ?? 0) <= time()) {
        nfeHomologationIssue($issues, 'certificate_expired', 'O A1 está fora do período de validade.');
        return null;
    }
    $cnpj = nfeCertificateIdentity($parsed, $identity['cert']);
    if (!$cnpj || $cnpj !== normalizeFiscalCnpj((string) $company['document'])) {
        nfeHomologationIssue($issues, 'certificate_identity', 'O CNPJ do A1 precisa corresponder ao da ótica.');
        return null;
    }
    $summary['identity_checked'] = true;
    if (!nfeTrustedCertificate($identity, $roots)) {
        nfeHomologationIssue($issues, 'certificate_chain', 'A cadeia do A1 não chegou a uma raiz ICP-Brasil configurada. Confira os intermediários no PFX.');
        return null;
    }
    $summary['chain_checked'] = true;
    return $identity;
}

/** A resposta pública contém apenas a conferência, nunca material do certificado. */
function nfeHomologationConfiguration(array $company): array
{
    $issues = [];
    $uf = strtoupper(trim((string) $company['state']));
    $authority = isset(NFE_SVRS_UFS[$uf]) ? 'SVRS' : null;
    if (!$authority || substr((string) $company['fiscal_city_code'], 0, 2) !== NFE_SVRS_UFS[$uf]) {
        nfeHomologationIssue($issues, 'issuer_uf', 'Confira a UF atendida pela SVRS e o código IBGE da ótica.', '/configuracoes/otica');
    }

    if (getenv('NFE_HOMOLOGATION_ENABLED') !== '1') {
        nfeHomologationIssue($issues, 'transmission_disabled', 'Ative o envio no servidor após confirmar o credenciamento em homologação.');
    }
    $series = filter_var(getenv('NFE_HOMOLOGATION_SERIES'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 889]]);
    $firstNumber = filter_var(getenv('NFE_HOMOLOGATION_FIRST_NUMBER'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999999]]);
    if (!$series || !$firstNumber) {
        nfeHomologationIssue($issues, 'sequence_missing', 'Configure a série e o primeiro número reservado para homologação.');
    }
    if (!defined('CURLOPT_SSLCERT_BLOB') || !defined('CURLOPT_SSLKEY_BLOB')) {
        nfeHomologationIssue($issues, 'curl_missing', 'O servidor precisa do cURL com suporte a certificado e chave em memória.');
    }
    $schema = NFE_PREVIEW_XSD;
    if (getenv('NFE_HOMOLOGATION_XSD_PATH')) {
        $customSchema = nfePrivatePath('NFE_HOMOLOGATION_XSD_PATH', $issues);
        if ($customSchema) {
            $schema = $customSchema;
        }
    }
    $certificate = ['configured' => false, 'valid_until' => null, 'identity_checked' => false, 'chain_checked' => false];
    $identity = nfeHomologationCertificate($company, $issues, $certificate);
    $public = [
        'environment' => 'homologation', 'authority' => $authority,
        'endpoint' => $authority ? NFE_SVRS_HOMOLOGATION . 'NfeAutorizacao/NFeAutorizacao4.asmx' : null,
        'certificate' => $certificate, 'issues' => $issues,
    ];
    return [
        'public' => $public, 'identity' => $identity, 'uf' => $uf,
        'series' => $series, 'first_number' => $firstNumber, 'schema' => $schema,
        'cnpj' => normalizeFiscalCnpj((string) $company['document']),
    ];
}

function nfeHomologationSaleIssues(array $company, array $sale): array
{
    $issues = [];
    $href = '/vendas/' . (int) $sale['id'] . '/editar';
    foreach (fiscalCheck((int) $company['id'], (int) $sale['id'], false)['issues'] as $issue) {
        nfeHomologationIssue($issues, $issue['field'], $issue['message'], $issue['href']);
    }
    if (count($sale['items']) !== 1 || $sale['status'] !== 'completed' || (float) $sale['total'] <= 0) {
        nfeHomologationIssue($issues, 'pilot_sale', 'Use uma venda concluída, com um item e valor maior que zero.', $href);
    }
    if (!nfeHomologationPayments($sale)) {
        nfeHomologationIssue($issues, 'payment', 'Registre um único pagamento em dinheiro, no valor total e com baixa na data da venda.', $href);
    }
    $uf = strtoupper((string) $company['state']);
    if (isset(NFE_SVRS_UFS[$uf]) && substr((string) $sale['client_fiscal_city_code'], 0, 2) !== NFE_SVRS_UFS[$uf]) {
        nfeHomologationIssue($issues, 'recipient_city_uf', 'O código IBGE do destinatário deve pertencer à UF da ótica.', $href);
    }
    return $issues;
}
