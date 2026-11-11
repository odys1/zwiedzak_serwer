<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Database.php';

$datasetPath = dirname(__DIR__, 2) . '/data/wikidata-polish-castles.json';
if (!is_file($datasetPath) || !is_readable($datasetPath)) {
    fwrite(STDERR, "Dataset not found: {$datasetPath}\n");
    exit(1);
}

try {
    $records = json_decode(
        (string) file_get_contents($datasetPath),
        true,
        64,
        JSON_THROW_ON_ERROR
    );
    if (!is_array($records)) {
        throw new RuntimeException('Dataset must be a JSON array.');
    }

    $config = Config::load();
    $db = Database::connect($config);
    $db->beginTransaction();

    $systemEmail = 'open-data-import@zwiedzak.invalid';
    $findSystemUser = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $findSystemUser->execute([$systemEmail]);
    $systemUserId = $findSystemUser->fetchColumn();

    if (!is_string($systemUserId)) {
        $systemUserId = generateUuidV4();
        $createSystemUser = $db->prepare(
            'INSERT INTO users (id, email, password_hash, role) VALUES (?, ?, ?, ?)'
        );
        $createSystemUser->execute([
            $systemUserId,
            $systemEmail,
            password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
            'admin',
        ]);
    }

    $selectBySource = $db->prepare(
        'SELECT id FROM places WHERE source_name = ? AND source_id = ? LIMIT 1'
    );
    $findDuplicate = $db->prepare(
        "SELECT id FROM places
          WHERE visibility = 'public'
            AND normalized_name = ?
            AND latitude BETWEEN ? AND ?
            AND longitude BETWEEN ? AND ?
          LIMIT 1"
    );
    $insertPlace = $db->prepare(
        "INSERT INTO places
            (id, owner_id, name, normalized_name, description, category,
             latitude, longitude, visibility, status, source_name, source_id,
            source_url, source_license, location_precision)
         VALUES (?, ?, ?, ?, ?, 'zamek', ?, ?, 'public', 'approved', 'Wikidata', ?, ?, 'CC0 1.0', 'approximate')
         ON DUPLICATE KEY UPDATE
            name = VALUES(name),
            normalized_name = VALUES(normalized_name),
            description = VALUES(description),
            latitude = VALUES(latitude),
            longitude = VALUES(longitude),
            source_url = VALUES(source_url),
            source_license = VALUES(source_license),
            location_precision = VALUES(location_precision)"
    );

    $inserted = 0;
    $updated = 0;
    $skipped = 0;
    foreach ($records as $record) {
        if (
            !is_array($record) ||
            !isset($record['sourceId'], $record['name'], $record['latitude'], $record['longitude']) ||
            !is_string($record['sourceId']) ||
            preg_match('/^Q[1-9][0-9]*$/', $record['sourceId']) !== 1 ||
            !is_string($record['name']) ||
            trim($record['name']) === '' ||
            !is_numeric($record['latitude']) ||
            !is_numeric($record['longitude'])
        ) {
            $skipped++;
            continue;
        }

        $name = trim($record['name']);
        $latitude = (float) $record['latitude'];
        $longitude = (float) $record['longitude'];
        if (
            mb_strlen($name, 'UTF-8') > 150 ||
            $latitude < 49 || $latitude > 55 ||
            $longitude < 14 || $longitude > 24.2
        ) {
            $skipped++;
            continue;
        }

        $normalizedName = normalizePlaceName($name);
        $selectBySource->execute(['Wikidata', $record['sourceId']]);
        $existing = $selectBySource->fetchColumn();
        if (is_string($existing)) {
            $updated++;
        } else {
            $latitudeDelta = 100 / 111_320;
            $longitudeDelta = 100 / (111_320 * max(abs(cos(deg2rad($latitude))), 0.01));
            $findDuplicate->execute([
                $normalizedName,
                $latitude - $latitudeDelta,
                $latitude + $latitudeDelta,
                $longitude - $longitudeDelta,
                $longitude + $longitudeDelta,
            ]);
            if ($findDuplicate->fetchColumn()) {
                $skipped++;
                continue;
            }
            $inserted++;
        }

        $description = $record['description'] ?? null;
        if (!is_string($description) || trim($description) === '') {
            $description = null;
        } else {
            $description = mb_substr(trim($description), 0, 10_000, 'UTF-8');
        }

        $insertPlace->execute([
            generateUuidV4(),
            $systemUserId,
            $name,
            $normalizedName,
            $description,
            $latitude,
            $longitude,
            $record['sourceId'],
            'https://www.wikidata.org/wiki/' . $record['sourceId'],
        ]);
    }

    $db->commit();
    printf(
        "Import complete: %d inserted, %d refreshed, %d skipped, %d source records.\n",
        $inserted,
        $updated,
        $skipped,
        count($records)
    );
} catch (Throwable $error) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Import failed: ' . $error->getMessage() . "\n");
    exit(1);
}

function normalizePlaceName(string $name): string
{
    $name = strtr($name, ['ł' => 'l', 'Ł' => 'L']);
    $normalized = function_exists('iconv')
        ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)
        : false;
    if ($normalized === false) {
        $normalized = $name;
    }
    return trim(preg_replace('/[^a-z0-9]+/i', ' ', strtolower($normalized)) ?? '');
}

function generateUuidV4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20)
    );
}
