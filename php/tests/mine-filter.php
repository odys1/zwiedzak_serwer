<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Jwt.php';
require_once __DIR__ . '/group-fixtures.php';

function mineUuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
        . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

function mineRequest(string $method, string $path, ?string $token = null, ?array $body = null): array
{
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
        if (isset($GLOBALS['testGroups'][$token])) {
            $headers[] = 'X-Group-Id: ' . $GLOBALS['testGroups'][$token];
        }
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $response = file_get_contents('http://127.0.0.1:3000' . $path, false, $context);
    preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match);
    return [(int) ($match[1] ?? 0), json_decode((string) $response, true)];
}

function mineExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = Config::load();
$db = Database::connect($config);
$me = mineUuid();
$other = mineUuid();
$ownPlace = mineUuid();
$libraryPlace = mineUuid();
$foreignPlace = mineUuid();
$token = Jwt::issue($me, 'user', $config['jwt_secret']);
$group = null;

try {
    $user = $db->prepare('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)');
    foreach ([$me, $other] as $id) {
        $user->execute([$id, $id . '@example.invalid', 'test']);
    }
    $group = createTestGroup($db, $me);
    $GLOBALS['testGroups'][$token] = $group;
    $place = $db->prepare(
        "INSERT INTO places (id, owner_id, name, normalized_name, category, latitude, longitude, visibility, status)
         VALUES (?, ?, ?, ?, 'inne', 10.5, 20.5, ?, ?)"
    );
    $place->execute([$ownPlace, $me, 'Mine own', 'mine own', 'public', 'approved']);
    $place->execute([$libraryPlace, $other, 'Mine library', 'mine library', 'public', 'approved']);
    $place->execute([$foreignPlace, $other, 'Mine foreign', 'mine foreign', 'public', 'approved']);
    $db->prepare('INSERT INTO group_places (group_id, place_id) VALUES (?, ?)')->execute([$group, $ownPlace]);

    $query = '/api/v1/places/nearby?lat=10.5&lng=20.5&radiusMeters=1000';
    $ids = static fn(array $result): array => array_column($result[1]['items'] ?? [], 'id');

    mineExpect(mineRequest('GET', $query . '&mine=true')[0] === 401, 'mine requires login');
    mineExpect(mineRequest('GET', $query . '&mine=x', $token)[0] === 400, 'invalid mine');

    $all = $ids(mineRequest('GET', $query, $token));
    mineExpect(in_array($libraryPlace, $all, true) && in_array($foreignPlace, $all, true), 'all shows public');
    mineExpect(in_array($ownPlace, $all, true), 'own public place missing');

    $mine = $ids(mineRequest('GET', $query . '&mine=true', $token));
    mineExpect($mine === [$ownPlace], 'mine contains only own place');

    mineExpect(mineRequest('PATCH', '/api/v1/places/' . $libraryPlace, $token, ['name' => 'Mine library'])[0] === 200, 'foreign edit allowed');
    mineExpect(mineRequest('PATCH', '/api/v1/places/' . $libraryPlace, $token, ['visited' => true])[0] === 200, 'foreign visited allowed');
    mineExpect(mineRequest('PUT', '/api/v1/places/' . $foreignPlace . '/me', $token, ['status' => 'planned'])[0] === 200, 'add to list');

    $mine = $ids(mineRequest('GET', $query . '&mine=true', $token));
    sort($mine);
    $expected = [$ownPlace, $libraryPlace, $foreignPlace];
    sort($expected);
    mineExpect($mine === $expected, 'mine includes list entries and own');

    $search = mineRequest('GET', '/api/v1/places/search?mine=true&visited=false', $token);
    $found = $ids($search);
    sort($found);
    $planned = [$ownPlace, $foreignPlace];
    sort($planned);
    mineExpect($found === $planned, 'search mine + not visited');
    mineExpect(mineRequest('GET', '/api/v1/places/search?mine=true')[0] === 401, 'search mine requires login');

    echo "Mine filter tests passed.\n";
} finally {
    deleteTestGroup($db, $group);
    $db->prepare('DELETE FROM places WHERE id IN (?, ?, ?)')->execute([$ownPlace, $libraryPlace, $foreignPlace]);
    $db->prepare('DELETE FROM users WHERE id IN (?, ?)')->execute([$me, $other]);
}
