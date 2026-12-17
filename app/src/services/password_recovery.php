<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

const PASSWORD_RESET_MESSAGE = 'Se o e-mail estiver cadastrado, você receberá um link para redefinir sua senha.';
const PASSWORD_RESET_MINUTES = 30;

/** O link é construído somente a partir da URL definida pelo operador. */
function passwordResetConfiguration(): ?array
{
    if (appConfig('PASSWORD_RESET_ENABLED') !== '1') {
        return null;
    }
    $localTest = appConfig('MAIL_LOCAL_TEST') === '1';
    $url = rtrim(appConfig('PASSWORD_RESET_BASE_URL'), '/');
    $parts = parse_url($url);
    $key = appConfig('PASSWORD_RESET_KEY');
    $host = appConfig('MAIL_HOST');
    $port = filter_var(appConfig('MAIL_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $encryption = appConfig('MAIL_ENCRYPTION');
    $sender = appConfig('MAIL_FROM_EMAIL');
    if (!$parts || !filter_var($url, FILTER_VALIDATE_URL) || empty($parts['host'])
        || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])
        || !preg_match('/^[0-9a-fA-F]{64}$/D', $key) || !filter_var($sender, FILTER_VALIDATE_EMAIL) || !$port) {
        return null;
    }
    if ($localTest) {
        if (!in_array($host, ['mailpit', 'localhost', '127.0.0.1'], true)
            || !in_array($parts['host'], ['localhost', '127.0.0.1'], true)
            || ($parts['scheme'] ?? '') !== 'http' || $encryption !== 'none') {
            return null;
        }
    } elseif (($parts['scheme'] ?? '') !== 'https' || !in_array($encryption, ['tls', 'ssl'], true)
        || $host === '' || appConfig('MAIL_USERNAME') === '' || appConfig('MAIL_PASSWORD') === '') {
        return null;
    }
    if (!class_exists(PHPMailer::class)) {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            return null;
        }
        require_once $autoload;
    }
    if (!class_exists(PHPMailer::class)) {
        return null;
    }
    return [
        'url' => $url, 'key' => hex2bin($key), 'host' => $host, 'port' => $port,
        'encryption' => $encryption, 'sender' => $sender, 'local_test' => $localTest,
    ];
}

function passwordResetClientIp(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (appConfig('PASSWORD_RESET_TRUST_PROXY') === '1') {
        $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        // O Nginx do Compose substitui esse cabeçalho pelo endereço real do cliente.
        if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
            $ip = $forwarded;
        }
    }
    return $ip;
}

/** Contadores por janela persistidos no banco, inclusive quando o cliente troca de sessão. */
function passwordResetRateAllowed(string $scope, int $limit, int $seconds): bool
{
    $key = hash('sha256', $scope);
    $window = date('Y-m-d H:i:s', intdiv(time(), $seconds) * $seconds);
    return inTransaction(static function () use ($key, $window, $limit): bool {
        executeQuery(
            'INSERT INTO password_reset_rate_limits (scope_hash, window_start, attempts) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE attempts = LEAST(attempts + 1, 1000000)',
            [$key, $window],
        );
        $attempts = fetchValue(
            'SELECT attempts FROM password_reset_rate_limits WHERE scope_hash = ? AND window_start = ?',
            [$key, $window],
        );
        return (int) $attempts <= $limit;
    });
}

/** O token vem de um seletor aleatório e um segredo privado. O banco guarda só o hash do token. */
function passwordResetToken(string $selector, string $key): string
{
    return hash_hmac('sha256', 'ocular-password-reset:' . $selector, $key);
}

/** Invalidar links emitidos antes de uma alteração de e-mail ou senha. */
function passwordResetAccountState(array $user): string
{
    return hash('sha256', $user['email'] . "\0" . $user['password_hash'] . "\0" . $user['auth_version']);
}

function queuePasswordReset(string $email, array $config): void
{
    $ip = passwordResetClientIp();
    if (!passwordResetRateAllowed('forgot-ip:' . $ip, 12, 900)) {
        return;
    }
    $addressKey = hash_hmac('sha256', $email, $config['key']);
    if (!passwordResetRateAllowed('forgot-email:' . $addressKey, 3, 3600)
        || strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    $user = fetchOne('SELECT id, email, password_hash, auth_version, active FROM users WHERE email = ?', [$email]);
    if (!$user || !$user['active']) {
        return;
    }
    if (!passwordResetRateAllowed('forgot-user:' . (int) $user['id'], 3, 3600)) {
        return;
    }
    $selector = bin2hex(random_bytes(32));
    insertRow('password_resets', [
        'user_id' => $user['id'],
        'selector' => $selector,
        'token_hash' => hash('sha256', passwordResetToken($selector, $config['key'])),
        'account_state_hash' => passwordResetAccountState($user),
        'expires_at' => date('Y-m-d H:i:s', time() + PASSWORD_RESET_MINUTES * 60),
    ]);
    auditLog('password_reset_requested', 'user', (int) $user['id'], 'Recuperação de senha solicitada.', null, null);
}

function sendPasswordResetEmail(string $email, string $token, array $config): void
{
    $link = $config['url'] . '/#/redefinir-senha?token=' . $token;
    $safeLink = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->CharSet = 'UTF-8';
    $mail->Host = $config['host'];
    $mail->Port = $config['port'];
    $mail->Timeout = 10;
    $mail->Timelimit = 10;
    $mail->SMTPAuth = !$config['local_test'];
    $mail->SMTPAutoTLS = !$config['local_test'];
    if (!$config['local_test']) {
        $mail->Username = appConfig('MAIL_USERNAME');
        $mail->Password = appConfig('MAIL_PASSWORD');
        $mail->SMTPSecure = $config['encryption'] === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
    }
    $mail->setFrom($config['sender'], appConfig('MAIL_FROM_NAME'));
    $mail->addAddress($email);
    $mail->Subject = 'Redefinição de senha do Ocular';
    $mail->isHTML(true);
    $mail->Body = '<h2>Redefina sua senha</h2><p>Recebemos uma solicitação para redefinir sua senha no Ocular.</p>'
        . '<p><a href="' . $safeLink . '">Criar uma nova senha</a></p>'
        . '<p>O link é válido por até 30 minutos a partir da solicitação. Se você não fez esse pedido, ignore esta mensagem.</p>';
    $mail->AltBody = "Redefina sua senha no Ocular:\n" . $link
        . "\n\nO link é válido por até 30 minutos a partir da solicitação. Se você não fez esse pedido, ignore esta mensagem.";
    $mail->send();
}

/** Um worker assume o envio, e uma tentativa abandonada pode voltar à fila depois de 90 segundos. */
function claimPasswordResetEmail(): ?array
{
    return inTransaction(static function (): ?array {
        $reset = fetchOne(
            "SELECT * FROM password_resets
             WHERE mail_status IN ('pending', 'sending') AND next_attempt_at <= NOW()
               AND used_at IS NULL AND expires_at > NOW() AND mail_attempts < 3
             ORDER BY id LIMIT 1 FOR UPDATE",
        );
        if (!$reset) {
            return null;
        }
        executeQuery(
            "UPDATE password_resets SET mail_status = 'sending', mail_attempts = mail_attempts + 1,
             next_attempt_at = DATE_ADD(NOW(), INTERVAL 90 SECOND) WHERE id = ?",
            [$reset['id']],
        );
        $reset['mail_attempts'] = (int) $reset['mail_attempts'] + 1;
        return $reset;
    });
}

function finishPasswordResetEmail(array $reset, string $status): void
{
    executeQuery(
        "UPDATE password_resets SET mail_status = ?, next_attempt_at = DATE_ADD(NOW(), INTERVAL 30 SECOND)
         WHERE id = ? AND mail_status = 'sending' AND mail_attempts = ? AND used_at IS NULL",
        [$status, $reset['id'], $reset['mail_attempts']],
    );
}

function processPasswordResetEmails(): int
{
    $config = passwordResetConfiguration();
    if (!$config) {
        return 0;
    }
    $sent = 0;
    for ($index = 0; $index < 5; $index++) {
        $reset = claimPasswordResetEmail();
        if (!$reset) {
            break;
        }
        $user = fetchOne('SELECT id, email, password_hash, auth_version, active FROM users WHERE id = ?', [$reset['user_id']]);
        $token = passwordResetToken($reset['selector'], $config['key']);
        if (!$user || !$user['active'] || !hash_equals($reset['account_state_hash'], passwordResetAccountState($user))
            || !hash_equals($reset['token_hash'], hash('sha256', $token))) {
            finishPasswordResetEmail($reset, 'cancelled');
            continue;
        }
        try {
            sendPasswordResetEmail($user['email'], $token, $config);
            finishPasswordResetEmail($reset, 'sent');
            $sent++;
        } catch (Throwable $exception) {
            // Um erro SMTP pode conter informações privadas. O log não inclui credenciais ou links.
            error_log('[worker] Falha no envio de recuperação de senha (registro ' . (int) $reset['id'] . ').');
            finishPasswordResetEmail($reset, $reset['mail_attempts'] >= 3 ? 'failed' : 'pending');
        }
    }
    return $sent;
}

function cleanupPasswordRecovery(): void
{
    executeQuery('DELETE FROM password_resets WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
    executeQuery('DELETE FROM password_reset_rate_limits WHERE window_start < DATE_SUB(NOW(), INTERVAL 2 DAY)');
}

/** Consumo atômico: primeiro bloqueia o usuário, depois o token. */
function resetUserPassword(string $token, string $password): ?int
{
    $tokenHash = hash('sha256', $token);
    $candidate = fetchOne('SELECT user_id FROM password_resets WHERE token_hash = ?', [$tokenHash]);
    if (!$candidate) {
        return null;
    }
    return inTransaction(static function () use ($candidate, $tokenHash, $password): ?int {
        $user = fetchOne('SELECT id, email, password_hash, auth_version, active FROM users WHERE id = ? FOR UPDATE', [$candidate['user_id']]);
        if (!$user || !$user['active']) {
            return null;
        }
        $reset = fetchOne(
            'SELECT account_state_hash FROM password_resets
             WHERE token_hash = ? AND user_id = ? AND used_at IS NULL AND expires_at > NOW() FOR UPDATE',
            [$tokenHash, $user['id']],
        );
        if (!$reset || !hash_equals($reset['account_state_hash'], passwordResetAccountState($user))) {
            return null;
        }
        executeQuery(
            'UPDATE users SET password_hash = ?, auth_version = auth_version + 1 WHERE id = ?',
            [password_hash($password, PASSWORD_DEFAULT), $user['id']],
        );
        executeQuery(
            "UPDATE password_resets SET used_at = NOW(), mail_status = IF(mail_status = 'sent', 'sent', 'cancelled')
             WHERE user_id = ? AND used_at IS NULL",
            [$user['id']],
        );
        executeQuery('DELETE FROM user_sessions WHERE user_id = ?', [$user['id']]);
        return (int) $user['id'];
    });
}
