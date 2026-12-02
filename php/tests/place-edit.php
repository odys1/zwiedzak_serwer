<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Jwt.php';
require_once __DIR__ . '/group-fixtures.php';

function editTestUuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
        . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

function editRequest(string $method, string $path, ?string $token = null, ?array $body = null): array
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
        throw new RuntimeException('Place edit request failed.');
    }
    return [(int) $match[1], json_decode($response, true, 64, JSON_THROW_ON_ERROR)];
}

function expectEditStatus(array $result, int $status): array
{
    if ($result[0] !== $status) {
        throw new RuntimeException('Expected HTTP ' . $status . ', got ' . $result[0] . ': ' . json_encode($result[1]));
    }
    return $result[1];
}

$config = Config::load();
$db = Database::connect($config);
$owner = editTestUuid();
$other = editTestUuid();
$privatePlace = editTestUuid();
$publicPlace = editTestUuid();
$pendingPlace = editTestUuid();
$competitor = editTestUuid();
$token = Jwt::issue($owner, 'user', $config['jwt_secret']);
$otherToken = Jwt::issue($other, 'user', $config['jwt_secret']);
$group = null;
$otherGroup = null;

try {
    $user = $db->prepare('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)');
    foreach ([$owner, $other] as $id) {
        $user->execute([$id, $id . '@example.invalid', 'test']);
    }
    $group = createTestGroup($db, $owner);
    $otherGroup = createTestGroup($db, $other);
    $GLOBALS['testGroups'] = [$token => $group, $otherToken => $otherGroup];
    $place = $db->prepare(
        'INSERT INTO places (id, owner_id, name, normalized_name, category, latitude, longitude, visibility, status)
         VALUES (?, ?, ?, ?, ?, -80, -170, ?, ?)'
    );
    $place->execute([$privatePlace, $owner, 'Private place', 'private place', 'zamek', 'private', 'approved']);
    $place->execute([$publicPlace, $owner, 'Public place', 'public place', 'zamek', 'public', 'approved']);
    $place->execute([$pendingPlace, $owner, 'Pending place', 'pending place', 'zamek', 'public', 'pending']);
    $db->prepare('UPDATE places SET latitude = -75 WHERE id = ?')->execute([$pendingPlace]);
    $imageId = editTestUuid();
    $db->prepare('INSERT INTO place_images (id, place_id, added_by, image_url) VALUES (?, ?, ?, ?)')
        ->execute([$imageId, $privatePlace, $owner, 'https://example.com/photo.jpg']);
    $db->prepare('INSERT INTO group_images (group_id, image_id) VALUES (?, ?)')->execute([$group, $imageId]);

    $ownerDetails = expectEditStatus(editRequest('GET', '/api/v1/places/' . $privatePlace, $token), 200);
    if (!$ownerDetails['canEdit']) {
        throw new RuntimeException('Owner cannot identify an editable place.');
    }
    $publicDetails = expectEditStatus(editRequest('GET', '/api/v1/places/' . $publicPlace, $otherToken), 200);
    if (!$publicDetails['canEdit']) {
        throw new RuntimeException('A logged-in user should be able to edit a visible public place.');
    }
    expectEditStatus(editRequest('GET', '/api/v1/places/' . $publicPlace), 200);
    $pendingDetails = expectEditStatus(editRequest('GET', '/api/v1/places/' . $pendingPlace, $token), 200);
    if (!$pendingDetails['canEdit'] || $pendingDetails['status'] !== 'pending') {
        throw new RuntimeException('Owner cannot open their pending place for editing.');
    }
    expectEditStatus(editRequest('GET', '/api/v1/places/' . $pendingPlace, $otherToken), 404);
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, null, ['name' => 'Changed']), 401);
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, $otherToken, ['name' => 'Changed']), 404);
    $foreignEdit = expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $publicPlace, $otherToken, ['description' => 'Od innego']), 200);
    if ($foreignEdit['copied'] || $foreignEdit['id'] !== $publicPlace) {
        throw new RuntimeException('Foreign edit must keep the original place ID.');
    }
    $copyDetails = expectEditStatus(editRequest('GET', '/api/v1/places/' . $foreignEdit['id'], $otherToken), 200);
    $originalDetails = expectEditStatus(editRequest('GET', '/api/v1/places/' . $publicPlace), 200);
    if ($copyDetails['description'] !== 'Od innego' || $originalDetails['description'] === 'Od innego') {
        throw new RuntimeException('Personal change must not affect the original.');
    }
    $mineList = expectEditStatus(editRequest('GET', '/api/v1/me/places', $otherToken), 200);
    if (!in_array($foreignEdit['id'], array_column($mineList['items'], 'id'), true)) {
        throw new RuntimeException('Place was not assigned to the editing user.');
    }
    $shared = expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $publicPlace, $otherToken, [
        'description' => 'Wspolny opis', 'applyToShared' => true,
    ]), 400);
    $originalDetails = expectEditStatus(editRequest('GET', '/api/v1/places/' . $publicPlace), 200);
    if ($originalDetails['description'] === 'Wspolny opis') {
        throw new RuntimeException('applyToShared changed the shared place.');
    }
    $mineList = expectEditStatus(editRequest('GET', '/api/v1/me/places', $otherToken), 200);
    if (!in_array($publicPlace, array_column($mineList['items'], 'id'), true)) {
        throw new RuntimeException('Shared place was not assigned to the editing user.');
    }
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, $token, ['visibility' => 'private']), 400);
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, $token, ['status' => 'approved']), 400);
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, $token, ['visited' => null]), 400);
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, $token, ['name' => 'x', 'visited' => true]), 400);

    $edited = expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, $token, [
        'name' => '  Zmieniony dwór  ',
        'category' => 'dwor',
        'description' => 'Nowy opis',
        'address' => null,
        'latitude' => -79.5,
        'longitude' => -169.5,
        'hasAccommodation' => true,
        'hasFood' => false,
        'visited' => true,
    ]), 200);
    if ($edited['visitStatus'] !== 'visited' || !is_string($edited['lastVisitedAt'])) {
        throw new RuntimeException('Checked edit did not record a visit.');
    }
    $details = expectEditStatus(editRequest('GET', '/api/v1/places/' . $privatePlace, $token), 200);
    if ($details['name'] !== 'Zmieniony dwór' || $details['category'] !== 'dwor' ||
        $details['latitude'] !== -79.5 || $details['longitude'] !== -169.5 ||
        !$details['hasAccommodation'] || $details['hasFood'] || count($details['images']) !== 1 ||
        $details['lastVisitedAt'] !== $edited['lastVisitedAt']) {
        throw new RuntimeException('Edited fields, existing image or visit did not round-trip.');
    }
    $history = expectEditStatus(editRequest('GET', '/api/v1/places/' . $privatePlace . '/visits', $token), 200);
    if (count($history['items']) !== 1) {
        throw new RuntimeException('Invalid edit must not record a visit.');
    }
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, $token, ['visited' => true]), 200);
    $unchecked = expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, $token, ['visited' => false]), 200);
    $history = expectEditStatus(editRequest('GET', '/api/v1/places/' . $privatePlace . '/visits', $token), 200);
    if ($unchecked['visitStatus'] !== 'planned' || count($history['items']) !== 2 ||
        $unchecked['lastVisitedAt'] !== $history['items'][0]['visitedAt']) {
        throw new RuntimeException('Repeated and unchecked edits did not preserve the visit history.');
    }
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $privatePlace, $token, ['description' => null]), 200);
    $historyAfter = expectEditStatus(editRequest('GET', '/api/v1/places/' . $privatePlace . '/visits', $token), 200);
    if (count($historyAfter['items']) !== 2) {
        throw new RuntimeException('An edit without a checkbox must not add a visit.');
    }

    $publicEdit = expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $publicPlace, $token, ['name' => 'Renamed public place']), 200);
    if ($publicEdit['status'] !== 'approved') {
        throw new RuntimeException('Editing an approved public place changed its approval status.');
    }
    $publicDetails = expectEditStatus(editRequest('GET', '/api/v1/places/' . $publicPlace), 200);
    if ($publicDetails['name'] !== 'Renamed public place' || $publicDetails['canEdit']) {
        throw new RuntimeException('Public edit did not change the public place.');
    }
    $place->execute([$competitor, $other, 'Competing place', 'competing place', 'zamek', 'public', 'approved']);
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $publicPlace, $token, [
        'name' => 'Renamed public place', 'latitude' => -80, 'longitude' => -170, 'description' => 'Updated',
    ]), 200);
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $publicPlace, $token, [
        'name' => 'Another name',
    ]), 200);
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $publicPlace, $token, [
        'name' => 'Competing place', 'visited' => true,
    ]), 200);
    $publicHistory = expectEditStatus(editRequest('GET', '/api/v1/places/' . $publicPlace . '/visits', $token), 200);
    if (count($publicHistory['items']) !== 1) {
        throw new RuntimeException('A personal edit must record the visit.');
    }
    $publicDetails = expectEditStatus(editRequest('GET', '/api/v1/places/' . $publicPlace), 200);
    if ($publicDetails['name'] !== 'Competing place' || $publicDetails['description'] === 'Updated') {
        throw new RuntimeException('Public fields and group description were not separated.');
    }
    expectEditStatus(editRequest('PATCH', '/api/v1/places/' . $publicPlace, $token, [
        'name' => 'Competing place', 'confirmDistinct' => true,
    ]), 200);
    echo "Place editing integration tests passed.\n";
} finally {
    deleteTestGroup($db, $group);
    deleteTestGroup($db, $otherGroup);
    $deletePlaces = $db->prepare('DELETE FROM places WHERE owner_id IN (?, ?)');
    $deletePlaces->execute([$owner, $other]);
    $deleteUsers = $db->prepare('DELETE FROM users WHERE id IN (?, ?)');
    $deleteUsers->execute([$owner, $other]);
}
