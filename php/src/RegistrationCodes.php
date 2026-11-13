<?php
declare(strict_types=1);

final class RegistrationCodes
{
    public static function generate(): string
    {
        return str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
    }

    public static function hash(string $email, string $code, string $secret): string
    {
        return hash_hmac('sha256', strtolower(trim($email)) . ':' . $code, $secret);
    }

    public static function matches(string $email, string $code, string $storedHash, string $secret): bool
    {
        return hash_equals($storedHash, self::hash($email, $code, $secret));
    }
}
