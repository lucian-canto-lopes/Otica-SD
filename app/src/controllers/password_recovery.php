<?php
declare(strict_types=1);

function requireRecoveryPost(string $method): void
{
    if ($method !== 'POST') {
        sendError('Método não permitido.', 405);
    }
    if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
        sendError('Formato de requisição inválido.', 415);
    }
}

function handleForgotPassword(string $method, array $input): never
{
    requireRecoveryPost($method);
    $config = passwordResetConfiguration();
    if (!$config) {
        sendError('Recuperação de senha indisponível no momento. Entre em contato com o suporte.', 503);
    }
    $started = hrtime(true);
    $email = is_string($input['email'] ?? null) ? mb_strtolower(trim($input['email'])) : '';
    queuePasswordReset($email, $config);
    // O SMTP roda no worker. Mantém a resposta pública uniforme, inclusive para e-mails inexistentes.
    $minimum = 200000 + random_int(0, 30000);
    $elapsed = (int) ((hrtime(true) - $started) / 1000);
    if ($elapsed < $minimum) {
        usleep($minimum - $elapsed);
    }
    sendJson(['message' => PASSWORD_RESET_MESSAGE], 202);
}

function handleResetPassword(string $method, array $input): never
{
    requireRecoveryPost($method);
    if (!passwordResetRateAllowed('reset-ip:' . passwordResetClientIp(), 30, 900)) {
        sendError('Muitas tentativas. Aguarde alguns minutos e tente novamente.', 429);
    }
    $token = $input['token'] ?? null;
    $password = $input['password'] ?? null;
    $confirmation = $input['password_confirmation'] ?? null;
    if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/D', $token)) {
        sendError('Link de recuperação inválido ou expirado.');
    }
    if (!is_string($password) || mb_strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) {
        sendError('A nova senha deve ter pelo menos 8 caracteres e no máximo 72 bytes.');
    }
    if ($password !== $confirmation) {
        sendError('As senhas precisam ser iguais.');
    }
    $userId = resetUserPassword($token, $password);
    if ($userId === null) {
        sendError('Link de recuperação inválido ou expirado.');
    }
    auditLog('password_reset_completed', 'user', $userId, 'Senha redefinida e sessões encerradas.', null, null);
    if ((int) ($_SESSION['uid'] ?? 0) === $userId) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    sendJson(['ok' => true]);
}
