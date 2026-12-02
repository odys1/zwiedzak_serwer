<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Jwt.php';
require_once __DIR__ . '/group-fixtures.php';

function visitTestUuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
        . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

function visitRequest(string $method, string $path, ?string $token = null, ?array $body = null): array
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
    if ($response === false || !preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match)) {
        throw new RuntimeException('Visit API request failed.');
    }
    return [(int) $match[1], json_decode($response, true, 64, JSON_THROW_ON_ERROR)];
}

function expectVisitStatus(array $result, int $status): array
{
    if ($result[0] !== $status) {
        throw new RuntimeException('Expected HTTP ' . $status . ', got ' . $result[0] . ': ' . json_encode($result[1]));
    }
    return $result[1];
}

$config = Config::load();
$db = Database::connect($config);
$owner = visitTestUuid();
$other = visitTestUuid();
$publicPlace = visitTestUuid();
$token = Jwt::issue($owner, 'user', $config['jwt_secret']);
$otherToken = Jwt::issue($other, 'user', $config['jwt_secret']);
$group = null;
$otherGroup = null;

try {
    $insertUser = $db->prepare('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)');
    foreach ([$owner, $other] as $user) {
        $insertUser->execute([$user, $user . '@example.invalid', 'test']);
    }
    $group = createTestGroup($db, $owner);
    $otherGroup = createTestGroup($db, $other);
    $GLOBALS['testGroups'] = [$token => $group, $otherToken => $otherGroup];
    $insertPlace = $db->prepare(
        'INSERT INTO places (id, owner_id, name, normalized_name, category, latitude, longitude, visibility, status)
         VALUES (?, ?, ?, ?, ?, 50, 15, ?, ?)'
    );
    $insertPlace->execute([$publicPlace, $owner, 'Visit test place', 'visit test place', 'zamek', 'public', 'approved']);
    $db->prepare('INSERT INTO user_places (user_id, place_id, status) VALUES (?, ?, ?)')
        ->execute([$other, $publicPlace, 'visited']);
    $oldDetails = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $publicPlace, $otherToken), 200);
    if ($oldDetails['visitStatus'] !== 'visited' || $oldDetails['lastVisitedAt'] !== null) {
        throw new RuntimeException('Legacy status should not invent a visit date.');
    }

    $place = ['name' => 'Visit test private', 'category' => 'zamek', 'latitude' => 50,
        'longitude' => 15, 'visibility' => 'public', 'confirmDistinct' => true, 'visited' => false];
    $created = expectVisitStatus(visitRequest('POST', '/api/v1/places', $token, $place), 201);
    $privatePlace = $created['id'];
    if ($created['visitStatus'] !== 'planned' || $created['lastVisitedAt'] !== null) {
        throw new RuntimeException('Unchecked new place should be planned without a visit.');
    }
    $history = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $privatePlace . '/visits', $token), 200);
    if ($history['items'] !== []) {
        throw new RuntimeException('A planned place must not have a new visit.');
    }
    $otherPrivateHistory = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $privatePlace . '/visits', $otherToken), 200);
    if ($otherPrivateHistory['items'] !== []) {
        throw new RuntimeException('Visit history leaked across users.');
    }
    expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $publicPlace . '/visits'), 401);

    $place['visited'] = true;
    $visitedPlace = expectVisitStatus(visitRequest('POST', '/api/v1/places', $token, $place), 201);
    if ($visitedPlace['visitStatus'] !== 'visited' || !is_string($visitedPlace['lastVisitedAt'])) {
        throw new RuntimeException('Checked new place should record a visit.');
    }
    $initialHistory = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $visitedPlace['id'] . '/visits', $token), 200);
    if (count($initialHistory['items']) !== 1 || $initialHistory['items'][0]['visitedAt'] !== $visitedPlace['lastVisitedAt']) {
        throw new RuntimeException('Initial visit timestamp does not match the history.');
    }
    $place['visitStatus'] = 'avoid';
    $avoidPlace = expectVisitStatus(visitRequest('POST', '/api/v1/places', $token, $place), 201);
    $avoidHistory = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $avoidPlace['id'] . '/visits', $token), 200);
    $avoidDetails = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $avoidPlace['id'], $token), 200);
    $otherDetails = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $avoidPlace['id'], $otherToken), 200);
    if ($avoidPlace['visitStatus'] !== 'avoid' || count($avoidHistory['items']) !== 1 ||
        $avoidPlace['lastVisitedAt'] !== $avoidHistory['items'][0]['visitedAt'] ||
        $avoidDetails['markerColor'] !== 'red' || $otherDetails['visitStatus'] !== null) {
        throw new RuntimeException('New avoid place must record exactly one private visit.');
    }
    unset($place['visited']);
    $avoidOnly = expectVisitStatus(visitRequest('POST', '/api/v1/places', $token, $place), 201);
    $avoidOnlyHistory = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $avoidOnly['id'] . '/visits', $token), 200);
    if ($avoidOnly['visitStatus'] !== 'avoid' || count($avoidOnlyHistory['items']) !== 1) {
        throw new RuntimeException('Visit status alone must record one visit.');
    }
    $place['visited'] = false;
    expectVisitStatus(visitRequest('POST', '/api/v1/places', $token, $place), 400);
    $place['visited'] = true;
    $place['visitStatus'] = null;
    expectVisitStatus(visitRequest('POST', '/api/v1/places', $token, $place), 400);
    $place['visitStatus'] = 'invalid';
    expectVisitStatus(visitRequest('POST', '/api/v1/places', $token, $place), 400);
    unset($place['visitStatus']);
    $place['visited'] = null;
    expectVisitStatus(visitRequest('POST', '/api/v1/places', $token, $place), 400);
    unset($place['visited']);
    $legacyCreated = expectVisitStatus(visitRequest('POST', '/api/v1/places', $token, $place), 201);
    if (array_key_exists('visitStatus', $legacyCreated)) {
        throw new RuntimeException('Existing create-place response changed without a checkbox.');
    }

    $first = expectVisitStatus(visitRequest('PUT', '/api/v1/places/' . $publicPlace . '/me', $token, ['status' => 'visited']), 200);
    usleep(10000);
    $second = expectVisitStatus(visitRequest('PUT', '/api/v1/places/' . $publicPlace . '/me', $token, ['status' => 'visited']), 200);
    if (!is_string($first['lastVisitedAt']) || $second['lastVisitedAt'] <= $first['lastVisitedAt'] ||
        preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/', $second['lastVisitedAt']) !== 1) {
        throw new RuntimeException('Each checked save must record a new UTC visit time.');
    }
    $page = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $publicPlace . '/visits?limit=1', $token), 200);
    $next = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $publicPlace . '/visits?limit=1&offset=1', $token), 200);
    if (count($page['items']) !== 1 || !$page['hasMore'] || $page['items'][0]['visitedAt'] !== $second['lastVisitedAt'] ||
        count($next['items']) !== 1 || $next['hasMore'] || $next['items'][0]['visitedAt'] !== $first['lastVisitedAt']) {
        throw new RuntimeException('Visit history pagination or ordering is incorrect.');
    }
    $otherHistory = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $publicPlace . '/visits', $otherToken), 200);
    if ($otherHistory['items'] !== []) {
        throw new RuntimeException('Visit history leaked across users.');
    }

    $details = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $publicPlace, $token), 200);
    if ($details['lastVisitedAt'] !== $second['lastVisitedAt'] || $details['visitStatus'] !== 'visited') {
        throw new RuntimeException('Place details do not show the latest visit.');
    }
    $anonymous = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $publicPlace), 200);
    if ($anonymous['lastVisitedAt'] !== null) {
        throw new RuntimeException('Anonymous place details leaked a visit.');
    }
    $search = expectVisitStatus(visitRequest('GET', '/api/v1/places/search?name=Visit%20test%20place', $token), 200);
    $nearby = expectVisitStatus(visitRequest('GET', '/api/v1/places/nearby?lat=50&lng=15&radiusMeters=100', $token), 200);
    foreach ([$search, $nearby] as $list) {
        $byId = array_column($list['items'], null, 'id');
        if (($byId[$publicPlace]['lastVisitedAt'] ?? null) !== $second['lastVisitedAt']) {
            throw new RuntimeException('Place list does not show the latest visit.');
        }
    }
    $anonymousSearch = expectVisitStatus(visitRequest('GET', '/api/v1/places/search?name=Visit%20test%20place'), 200);
    $anonymousNearby = expectVisitStatus(visitRequest('GET', '/api/v1/places/nearby?lat=50&lng=15&radiusMeters=100'), 200);
    foreach ([$anonymousSearch, $anonymousNearby] as $list) {
        $byId = array_column($list['items'], null, 'id');
        if (!isset($byId[$publicPlace]) || $byId[$publicPlace]['lastVisitedAt'] !== null) {
            throw new RuntimeException('Anonymous place list leaked a visit.');
        }
    }
    $mine = expectVisitStatus(visitRequest('GET', '/api/v1/me/places', $token), 200);
    $byId = array_column($mine['items'], null, 'id');
    if (($byId[$publicPlace]['lastVisitedAt'] ?? null) !== $second['lastVisitedAt'] ||
        ($byId[$privatePlace]['visitStatus'] ?? null) !== 'planned') {
        throw new RuntimeException('Personal list does not include visited and planned places.');
    }

    $planned = expectVisitStatus(visitRequest('PUT', '/api/v1/places/' . $publicPlace . '/me', $token, ['status' => 'planned']), 200);
    if ($planned['lastVisitedAt'] !== $second['lastVisitedAt']) {
        throw new RuntimeException('Unchecking a visit must not erase its history.');
    }
    $avoid = expectVisitStatus(visitRequest('PUT', '/api/v1/places/' . $publicPlace . '/me', $token, ['status' => 'avoid']), 200);
    $history = expectVisitStatus(visitRequest('GET', '/api/v1/places/' . $publicPlace . '/visits', $token), 200);
    if (count($history['items']) !== 3 || $history['items'][0]['visitedAt'] !== $avoid['lastVisitedAt']) {
        throw new RuntimeException('Avoid status must record a visit without losing history.');
    }
    echo "Visit history integration tests passed.\n";
} finally {
    deleteTestGroup($db, $group);
    deleteTestGroup($db, $otherGroup);
    $deletePlaces = $db->prepare('DELETE FROM places WHERE owner_id = ?');
    $deletePlaces->execute([$owner]);
    $deleteUsers = $db->prepare('DELETE FROM users WHERE id IN (?, ?)');
    $deleteUsers->execute([$owner, $other]);
}
