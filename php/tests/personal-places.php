<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Jwt.php';
require_once __DIR__ . '/group-fixtures.php';

function personalUuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
        . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

function personalRequest(string $method, string $path, ?string $token = null, ?string $body = null, string $type = 'application/json'): array
{
    $headers = ['Content-Type: ' . $type];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
        if (isset($GLOBALS['testGroups'][$token])) {
            $headers[] = 'X-Group-Id: ' . $GLOBALS['testGroups'][$token];
        }
    }
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '',
        'ignore_errors' => true, 'timeout' => 30,
    ]]);
    $response = file_get_contents('http://127.0.0.1:3000' . $path, false, $context);
    if ($response === false || !preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match)) {
        throw new RuntimeException('Request failed: ' . $path);
    }
    return [(int) $match[1], $response];
}

function personalExpect(array $response, int $status): array
{
    if ($response[0] !== $status) {
        throw new RuntimeException("Expected $status, received {$response[0]}: {$response[1]}");
    }
    return json_decode($response[1], true, 64, JSON_THROW_ON_ERROR);
}

function personalCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = Config::load();
$db = Database::connect($config);
$alice = personalUuid();
$bob = personalUuid();
$tokenA = Jwt::issue($alice, 'user', $config['jwt_secret']);
$tokenB = Jwt::issue($bob, 'user', $config['jwt_secret']);
$placeId = null;
$imageId = null;
$aliceImageId = null;
$groupA = null;
$groupB = null;

try {
    $insert = $db->prepare('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)');
    foreach ([$alice, $bob] as $user) {
        $insert->execute([$user, $user . '@example.invalid', 'test']);
    }
    $groupA = createTestGroup($db, $alice);
    $groupB = createTestGroup($db, $bob);
    $GLOBALS['testGroups'] = [$tokenA => $groupA, $tokenB => $groupB];
    $created = personalExpect(personalRequest('POST', '/api/v1/places', $tokenA, json_encode([
        'name' => 'Personal place', 'category' => 'zamek', 'latitude' => 10, 'longitude' => 20,
        'description' => 'Shared description', 'confirmDistinct' => true,
    ], JSON_THROW_ON_ERROR)), 201);
    $placeId = $created['id'];
    personalCheck($created['visibility'] === 'public' && $created['status'] === 'approved', 'New place must be public immediately');
    $creatorList = personalExpect(personalRequest('GET', '/api/v1/me/places', $tokenA), 200);
    $creatorItems = array_column($creatorList['items'], null, 'id');
    personalCheck(($creatorItems[$placeId]['visitStatus'] ?? null) === 'planned', 'New place missing from creator list');
    $public = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId), 200);
    personalCheck($public['name'] === 'Personal place' && $public['images'] === [], 'Anonymous details');

    personalExpect(personalRequest('PATCH', '/api/v1/places/' . $placeId, $tokenB, json_encode([
        'name' => 'Bob personal place', 'address' => null, 'description' => null,
        'latitude' => 10.1, 'longitude' => 20.1, 'category' => 'inne',
        'hasFood' => true, 'hasAccommodation' => true, 'visited' => true,
    ], JSON_THROW_ON_ERROR)), 200);
    $bobDetails = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId, $tokenB), 200);
    $aliceDetails = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId, $tokenA), 200);
    personalCheck($bobDetails['name'] === 'Bob personal place' && $bobDetails['description'] === null &&
        $bobDetails['hasFood'] && $bobDetails['markerColor'] === 'green', 'Personal edit not returned');
    personalCheck($aliceDetails['name'] === 'Bob personal place' && $aliceDetails['description'] === 'Shared description' &&
        $aliceDetails['hasFood'] && $aliceDetails['markerColor'] === 'gray', 'Public fields or group description incorrect');
    foreach (['avoid', 'avoid', 'visited', 'planned'] as $status) {
        $result = personalExpect(personalRequest('PATCH', '/api/v1/places/' . $placeId, $tokenB,
            json_encode(['visitStatus' => $status], JSON_THROW_ON_ERROR)), 200);
        personalCheck($result['visitStatus'] === $status, 'Visit selection not saved');
        $history = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId . '/visits', $tokenB), 200);
        personalCheck(count($history['items']) === 1, 'Changing an existing visit added an extra visit');
    }
    $result = personalExpect(personalRequest('PATCH', '/api/v1/places/' . $placeId, $tokenB,
        '{"visitStatus":"avoid"}'), 200);
    $history = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId . '/visits', $tokenB), 200);
    personalCheck(count($history['items']) === 2 && $result['lastVisitedAt'] === $history['items'][0]['visitedAt'],
        'Marking an unvisited place as avoid must add one visit');
    foreach (['{"visitStatus":null}', '{"visitStatus":"invalid"}',
              '{"visitStatus":"avoid","visited":true}', '{"visitStatus":"planned","name":"x"}'] as $body) {
        personalExpect(personalRequest('PATCH', '/api/v1/places/' . $placeId, $tokenB, $body), 400);
    }
    $bobDetails = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId, $tokenB), 200);
    $aliceDetails = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId, $tokenA), 200);
    $history = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId . '/visits', $tokenB), 200);
    personalCheck($bobDetails['visitStatus'] === 'avoid' && $aliceDetails['visitStatus'] === 'planned' &&
        count($history['items']) === 2, 'Invalid edit or another user changed the visit selection');
    personalExpect(personalRequest('PUT', '/api/v1/places/' . $placeId . '/me', $tokenB, '{"status":"avoid"}'), 200);
    personalExpect(personalRequest('PATCH', '/api/v1/places/' . $placeId, $tokenB, '{"hasFood":false}'), 200);
    $bobDetails = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId, $tokenB), 200);
    personalCheck($bobDetails['markerColor'] === 'red' && !$bobDetails['hasFood'], 'Partial update changed status');
    personalExpect(personalRequest('PATCH', '/api/v1/places/' . $placeId, $tokenB, '{"applyToShared":true,"name":"Bad change"}'), 400);
    personalExpect(personalRequest('POST', '/api/v1/places/' . $placeId . '/images', $tokenB, '{"imageUrl":"https://example.com/image.jpg"}'), 400);

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/a9sAAAAASUVORK5CYII=', true);
    $boundary = 'test-' . bin2hex(random_bytes(8));
    $body = "--$boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"photo.png\"\r\n"
        . "Content-Type: image/png\r\n\r\n" . $png . "\r\n--$boundary--\r\n";
    $photo = personalExpect(personalRequest('POST', '/api/v1/places/' . $placeId . '/images', $tokenB,
        $body, 'multipart/form-data; boundary=' . $boundary), 201);
    $imageId = $photo['id'];
    $path = dirname(__DIR__, 2) . '/storage/images/' . $bob . '/' . $imageId;
    personalCheck(is_file($path), 'Image not stored in user directory');
    personalCheck(personalRequest('GET', $photo['imageUrl'], $tokenB)[0] === 200, 'Author cannot read image');
    personalCheck(personalRequest('GET', $photo['imageUrl'], $tokenA)[0] === 404, 'Other user can read image');
    personalCheck(personalRequest('GET', $photo['imageUrl'])[0] === 401, 'Anonymous image access');
    $bobDetails = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId, $tokenB), 200);
    $aliceDetails = personalExpect(personalRequest('GET', '/api/v1/places/' . $placeId, $tokenA), 200);
    personalCheck(count($bobDetails['images']) === 1 && $aliceDetails['images'] === [], 'Images leaked through details');

    foreach (['/api/v1/places/nearby?lat=10.1&lng=20.1&radiusMeters=1000',
              '/api/v1/places/search?name=Bob%20personal',
              '/api/v1/me/places'] as $url) {
        $list = personalExpect(personalRequest('GET', $url, $tokenB), 200);
        $items = array_column($list['items'], null, 'id');
        personalCheck(isset($items[$placeId]) && $items[$placeId]['name'] === 'Bob personal place' &&
            $items[$placeId]['markerColor'] === 'red' && $items[$placeId]['thumbnailUrl'] === $photo['imageUrl'],
            'Personal list result missing: ' . $url);
    }
    $otherList = personalExpect(personalRequest('GET', '/api/v1/places/search?name=Bob%20personal', $tokenA), 200);
    $items = array_column($otherList['items'], null, 'id');
    personalCheck(isset($items[$placeId]) && $items[$placeId]['thumbnailUrl'] === null &&
        $items[$placeId]['markerColor'] === 'gray', 'Another user saw personal list data');

    $alicePhoto = personalExpect(personalRequest('POST', '/api/v1/places/' . $placeId . '/images', $tokenA,
        $body, 'multipart/form-data; boundary=' . $boundary), 201);
    $aliceImageId = $alicePhoto['id'];
    personalCheck(is_file(dirname(__DIR__, 2) . '/storage/images/' . $alice . '/' . $aliceImageId),
        'Second user image not stored in their directory');
    personalCheck(personalRequest('GET', $alicePhoto['imageUrl'], $tokenB)[0] === 404,
        'Second user image accessible to first user');

    $legacy = dirname(__DIR__, 2) . '/storage/images/' . $imageId;
    if (!rename($path, $legacy)) {
        throw new RuntimeException('Could not simulate legacy storage');
    }
    personalCheck(personalRequest('GET', $photo['imageUrl'], $tokenB)[0] === 200, 'Legacy image not readable');
    echo "Personal place and image tests passed.\n";
} finally {
    if ($aliceImageId !== null) {
        $alicePath = dirname(__DIR__, 2) . '/storage/images/' . $alice . '/' . $aliceImageId;
        if (is_file($alicePath) && !unlink($alicePath)) {
            throw new RuntimeException('Failed to clean up second user test image.');
        }
    }
    if ($imageId !== null) {
        foreach ([
            dirname(__DIR__, 2) . '/storage/images/' . $bob . '/' . $imageId,
            dirname(__DIR__, 2) . '/storage/images/' . $imageId,
        ] as $path) {
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Failed to clean up test image.');
            }
        }
    }
    deleteTestGroup($db, $groupA);
    deleteTestGroup($db, $groupB);
    if ($placeId !== null) {
        $db->prepare('DELETE FROM places WHERE id = ?')->execute([$placeId]);
    }
    $db->prepare('DELETE FROM users WHERE id IN (?, ?)')->execute([$alice, $bob]);
}
