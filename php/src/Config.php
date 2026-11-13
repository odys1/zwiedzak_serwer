<?php
declare(strict_types=1);

final class Config
{
    public static function load(): array
    {
        $projectRoot = dirname(__DIR__, 2);
        $envFile = $projectRoot . DIRECTORY_SEPARATOR . '.env';

        if (is_file($envFile) && is_readable($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }

                [$key, $value] = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);
                if ($key === '' || getenv($key) !== false) {
                    continue;
                }
                if (strlen($value) >= 2 && (
                    ($value[0] === '"' && $value[-1] === '"') ||
                    ($value[0] === "'" && $value[-1] === "'")
                )) {
                    $value = substr($value, 1, -1);
                }
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }

        $databaseUrl = self::env('DATABASE_URL');
        if ($databaseUrl !== '') {
            $parts = parse_url($databaseUrl);
            if ($parts === false || ($parts['scheme'] ?? '') !== 'mysql') {
                throw new RuntimeException('DATABASE_URL must use the mysql:// scheme.');
            }
            $database = rawurldecode(ltrim($parts['path'] ?? '', '/'));
            $databaseConfig = [
                'host' => $parts['host'] ?? '127.0.0.1',
                'port' => $parts['port'] ?? 3306,
                'database' => $database,
                'username' => rawurldecode($parts['user'] ?? ''),
                'password' => rawurldecode($parts['pass'] ?? ''),
            ];
        } else {
            $databaseConfig = [
                'host' => self::env('DB_HOST', '127.0.0.1'),
                'port' => (int) self::env('DB_PORT', '3306'),
                'database' => self::env('DB_NAME'),
                'username' => self::env('DB_USER'),
                'password' => self::env('DB_PASSWORD'),
            ];
        }

        $jwtSecret = self::env('JWT_SECRET');
        if (strlen($jwtSecret) < 32) {
            throw new RuntimeException('JWT_SECRET must be at least 32 characters long.');
        }
        if ($databaseConfig['database'] === '' || $databaseConfig['username'] === '') {
            throw new RuntimeException('Set DATABASE_URL or DB_HOST, DB_NAME, DB_USER and DB_PASSWORD.');
        }

        return [
            'database' => $databaseConfig,
            'jwt_secret' => $jwtSecret,
            'mail' => [
                'host' => self::env('MAIL_HOST'),
                'port' => (int) self::env('MAIL_PORT', '587'),
                'username' => self::env('MAIL_USERNAME'),
                'password' => self::env('MAIL_PASSWORD'),
                'encryption' => strtolower(self::env('MAIL_ENCRYPTION', 'tls')),
                'from_address' => self::env('MAIL_FROM_ADDRESS'),
                'from_name' => self::env('MAIL_FROM_NAME', 'Zwiedzak'),
            ],
        ];
    }

    private static function env(string $name, string $default = ''): string
    {
        $value = getenv($name);
        return $value === false ? $default : $value;
    }
}
