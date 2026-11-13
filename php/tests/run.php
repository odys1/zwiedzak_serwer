<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Jwt.php';
require_once __DIR__ . '/../src/RegistrationCodes.php';
require_once __DIR__ . '/../src/RegistrationMailer.php';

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

for ($index = 0; $index < 32; $index++) {
    if (preg_match('/^\d{6}$/D', RegistrationCodes::generate()) !== 1) {
        throw new RuntimeException('Registration code did not contain exactly six digits.');
    }
}

$email = 'test@example.com';
$code = '004217';
$codeHash = RegistrationCodes::hash($email, $code, $secret);
if (!RegistrationCodes::matches($email, $code, $codeHash, $secret)) {
    throw new RuntimeException('Registration code hash did not verify.');
}
if (RegistrationCodes::matches($email, '004218', $codeHash, $secret)) {
    throw new RuntimeException('Registration code hash accepted a different code.');
}
if (RegistrationCodes::matches('other@example.com', $code, $codeHash, $secret)) {
    throw new RuntimeException('Registration code hash was not bound to its email.');
}
if (!RegistrationCodes::matches('TEST@example.com', $code, $codeHash, $secret)) {
    throw new RuntimeException('Registration code hash did not normalize the email.');
}
if (RegistrationCodes::matches($email, $code, $codeHash, 'different-secret-with-at-least-thirty-two-chars')) {
    throw new RuntimeException('Registration code hash accepted a different secret.');
}

try {
    (new RegistrationMailer([]))->sendVerificationCode($email, $code);
    throw new RuntimeException('Registration mailer accepted missing SMTP settings.');
} catch (EmailDeliveryException) {
}

echo "PHP authentication tests passed.\n";
