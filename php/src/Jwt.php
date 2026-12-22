<?php
declare(strict_types=1);

final class Jwt
{
    public static function issue(string $userId, string $role, string $secret, int $authVersion = 0): string
    {
        $now = time();
        $header = self::encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $payload = self::encode([
            'sub' => $userId,
            'role' => $role,
            'authVersion' => $authVersion,
            'iat' => $now,
            'exp' => $now + 7200,
        ]);
        $content = $header . '.' . $payload;
        $signature = self::base64UrlEncode(hash_hmac('sha256', $content, $secret, true));

        return $content . '.' . $signature;
    }

    public static function verify(string $token, string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$encodedHeader, $encodedPayload, $signature] = $parts;
        $header = self::decode($encodedHeader);
        $claims = self::decode($encodedPayload);
        if (!is_array($header) || ($header['alg'] ?? null) !== 'HS256' || !is_array($claims)) {
            return null;
        }

        $expected = self::base64UrlEncode(hash_hmac(
            'sha256',
            $encodedHeader . '.' . $encodedPayload,
            $secret,
            true
        ));
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        if (
            !isset($claims['sub'], $claims['role'], $claims['exp']) ||
            !is_string($claims['sub']) ||
            !in_array($claims['role'], ['user', 'admin'], true) ||
            !is_int($claims['exp']) ||
            $claims['exp'] <= time()
        ) {
            return null;
        }

        return $claims;
    }

    private static function encode(array $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return self::base64UrlEncode($json);
    }

    private static function decode(string $value): ?array
    {
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false) {
            return null;
        }
        try {
            $result = json_decode($decoded, true, 16, JSON_THROW_ON_ERROR);
            return is_array($result) ? $result : null;
        } catch (JsonException) {
            return null;
        }
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
