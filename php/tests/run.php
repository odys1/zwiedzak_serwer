<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Jwt.php';

$secret = 'test-secret-with-at-least-thirty-two-characters';
$token = Jwt::issue('a7ac83ef-2d60-4adf-a3ed-c33ea09b6d02', 'user', $secret);
$claims = Jwt::verify($token, $secret);

if (($claims['sub'] ?? null) !== 'a7ac83ef-2d60-4adf-a3ed-c33ea09b6d02') {
    throw new RuntimeException('JWT subject did not round-trip.');
}
if (($claims['role'] ?? null) !== 'user') {
    throw new RuntimeException('JWT role did not round-trip.');
}
if (Jwt::verify($token, 'different-secret-with-at-least-thirty-two-chars') !== null) {
    throw new RuntimeException('JWT verification accepted a different secret.');
}

$parts = explode('.', $token);
$parts[1] = rtrim(strtr(base64_encode('{"sub":"someone-else","role":"admin","exp":4102444800}'), '+/', '-_'), '=');
$tamperedToken = implode('.', $parts);
if (Jwt::verify($tamperedToken, $secret) !== null) {
    throw new RuntimeException('JWT verification accepted a modified payload.');
}

echo "PHP JWT tests passed.\n";
