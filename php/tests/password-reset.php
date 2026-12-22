<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/php/src/Config.php';
require_once $root . '/php/src/Database.php';
require_once $root . '/php/src/RegistrationCodes.php';

function requestPasswordTest(string $path, array $body, ?string $token = null): array
{
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => implode("\r\n", $headers),
        'content' => json_encode($body, JSON_THROW_ON_ERROR), 'ignore_errors' => true, 'timeout' => 15,
    ]]);
    $response = file_get_contents('http://127.0.0.1:3000' . $path, false, $context);
    if ($response === false || !preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match)) {
        throw new RuntimeException('Password test request failed.');
    }
    return [(int) $match[1], json_decode($response, true, 64, JSON_THROW_ON_ERROR)];
}

function passwordExpect(array $response, int $status): array
{
    if ($response[0] !== $status) {
        throw new RuntimeException("Expected $status, received {$response[0]}: " . json_encode($response[1]));
    }
    return $response[1];
}

$config = Config::load();
$db = Database::connect($config);
$id = 'a' . substr(bin2hex(random_bytes(16)), 0, 7) . '-0000-4000-8000-' . bin2hex(random_bytes(6));
$email = $id . '@example.invalid';
$unknown = requestPasswordTest('/api/v1/auth/password-reset', ['email' => $email]);
passwordExpect($unknown, 202);
$db->prepare('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)')
    ->execute([$id, $email, password_hash('old-password-test', PASSWORD_DEFAULT)]);
try {
    $oldToken = passwordExpect(requestPasswordTest('/api/v1/auth/login', [
        'email' => $email, 'password' => 'old-password-test',
    ]), 200)['accessToken'];
    $hash = RegistrationCodes::hash('password-reset:' . $email, '004217', $config['jwt_secret']);
    $db->prepare(
        'INSERT INTO password_resets (user_id, code_hash, expires_at, last_sent_at, send_window_started_at)
         VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), UTC_TIMESTAMP(), UTC_TIMESTAMP())'
    )->execute([$id, $hash]);
    $body = ['email' => $email, 'code' => '004218', 'newPassword' => 'new-password-test'];
    for ($i = 0; $i < 5; $i++) {
        passwordExpect(requestPasswordTest('/api/v1/auth/password-reset/confirm', $body), 400);
    }
    $body['code'] = '004217';
    passwordExpect(requestPasswordTest('/api/v1/auth/password-reset/confirm', $body), 400);
    $db->prepare('UPDATE password_resets SET failed_attempts = 0, expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE user_id = ?')
        ->execute([$id]);
    passwordExpect(requestPasswordTest('/api/v1/auth/password-reset/confirm', $body), 400);
    $db->prepare('UPDATE password_resets SET expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) WHERE user_id = ?')
        ->execute([$id]);
    passwordExpect(requestPasswordTest('/api/v1/auth/password-reset/confirm', $body), 200);
    passwordExpect(requestPasswordTest('/api/v1/auth/password-reset/confirm', $body), 400);
    passwordExpect(requestPasswordTest('/api/v1/me/password', [
        'currentPassword' => 'new-password-test', 'newPassword' => 'third-password-test',
    ], $oldToken), 401);
    passwordExpect(requestPasswordTest('/api/v1/auth/login', [
        'email' => $email, 'password' => 'old-password-test',
    ]), 401);
    $newToken = passwordExpect(requestPasswordTest('/api/v1/auth/login', [
        'email' => $email, 'password' => 'new-password-test',
    ]), 200)['accessToken'];
    passwordExpect(requestPasswordTest('/api/v1/me/password', [
        'currentPassword' => 'wrong-password', 'newPassword' => 'third-password-test',
    ], $newToken), 400);
    passwordExpect(requestPasswordTest('/api/v1/me/password', [
        'currentPassword' => 'new-password-test', 'newPassword' => 'third-password-test',
    ], $newToken), 200);
    passwordExpect(requestPasswordTest('/api/v1/me/password', [
        'currentPassword' => 'third-password-test', 'newPassword' => 'fourth-password-test',
    ], $newToken), 401);
    echo "Password reset tests passed.\n";
} finally {
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
}
