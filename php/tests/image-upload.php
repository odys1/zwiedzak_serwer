<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Jwt.php';
require_once __DIR__ . '/group-fixtures.php';

function testUuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
        . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

function request(string $method, string $path, ?string $token = null, ?string $body = null, ?string $contentType = null): array
{
    $headers = [];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
        if (isset($GLOBALS['testGroups'][$token])) {
            $headers[] = 'X-Group-Id: ' . $GLOBALS['testGroups'][$token];
        }
    }
    if ($contentType !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body ?? '',
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $result = file_get_contents('http://127.0.0.1:3000' . $path, false, $context);
    if ($result === false || !preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match)) {
        throw new RuntimeException('Image test request failed: ' . $method . ' ' . $path);
    }
    return [(int) $match[1], $result, $http_response_header];
}

function upload(string $place, ?string $token, string $bytes, string $type = 'image/png'): array
{
    $boundary = 'zwiedzak-' . bin2hex(random_bytes(12));
    $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"caption\"\r\n\r\nTest caption\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"image\"; filename=\"photo.png\"\r\n"
        . "Content-Type: {$type}\r\n\r\n" . $bytes . "\r\n--{$boundary}--\r\n";
    return request('POST', '/api/v1/places/' . $place . '/images', $token, $body, 'multipart/form-data; boundary=' . $boundary);
}

function expectStatus(array $response, int $status): void
{
    if ($response[0] !== $status) {
        throw new RuntimeException("Expected HTTP {$status}, got {$response[0]}: " . substr($response[1], 0, 300));
    }
}

$config = Config::load();
$db = Database::connect($config);
$owner = testUuid();
$other = testUuid();
$privatePlace = testUuid();
$publicPlace = testUuid();
$token = Jwt::issue($owner, 'user', $config['jwt_secret']);
$otherToken = Jwt::issue($other, 'user', $config['jwt_secret']);
$group = null;
$otherGroup = null;
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/a9sAAAAASUVORK5CYII=', true);
if ($png === false) {
    throw new RuntimeException('Invalid test image fixture.');
}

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
    $insertPlace->execute([$privatePlace, $owner, 'Image test', 'image test', 'zamek', 'private', 'approved']);
    $insertPlace->execute([$publicPlace, $owner, 'Image test', 'image test', 'zamek', 'public', 'approved']);

    foreach (['public'] as $visibility) {
        $placeBody = json_encode([
            'name' => 'Place with photos',
            'category' => 'zamek',
            'latitude' => 50,
            'longitude' => 15,
            'visibility' => $visibility,
            'confirmDistinct' => true,
        ], JSON_THROW_ON_ERROR);
        $createdPlace = request('POST', '/api/v1/places', $token, $placeBody, 'application/json');
        expectStatus($createdPlace, 201);
        $placeData = json_decode($createdPlace[1], true, 64, JSON_THROW_ON_ERROR);
        $newPlaceId = $placeData['id'];
        if ($placeData['status'] !== 'approved') {
            throw new RuntimeException('Unexpected status for newly created place.');
        }

        $uploadedImages = [];
        foreach ([$png, $png] as $photo) {
            $uploaded = upload($newPlaceId, $token, $photo);
            expectStatus($uploaded, 201);
            $uploadedImages[] = json_decode($uploaded[1], true, 64, JSON_THROW_ON_ERROR);
        }
        if ($uploadedImages[0]['id'] === $uploadedImages[1]['id']) {
            throw new RuntimeException('Both photos should have separate identifiers.');
        }
        expectStatus(upload($newPlaceId, $token, 'invalid image'), 400);
        $count = $db->prepare('SELECT COUNT(*) FROM place_images WHERE place_id = ?');
        $count->execute([$newPlaceId]);
        if ((int) $count->fetchColumn() !== 2) {
            throw new RuntimeException('Failed upload changed the place or its successful photos.');
        }
        foreach ($uploadedImages as $uploadedImage) {
            expectStatus(request('GET', $uploadedImage['imageUrl'], $token), 200);
            expectStatus(request('GET', $uploadedImage['imageUrl']), 401);
        }
        if ($visibility === 'public') {
            $details = request('GET', '/api/v1/places/' . $newPlaceId, $token);
            expectStatus($details, 200);
            $place = json_decode($details[1], true, 64, JSON_THROW_ON_ERROR);
            if (count($place['images']) !== 2) {
                throw new RuntimeException('New place does not contain both photos.');
            }
        }
    }

    expectStatus(upload($privatePlace, null, $png), 401);
    expectStatus(upload($privatePlace, $otherToken, $png), 404);
    expectStatus(upload($privatePlace, $token, 'not an image'), 400);
    expectStatus(upload($privatePlace, $token, $png . str_repeat('x', 10 * 1024 * 1024 + 1 - strlen($png))), 413);
    expectStatus(upload($privatePlace, $token, str_repeat('x', 12 * 1024 * 1024)), 413);

    $exactLimitImage = $png . str_repeat('x', 10 * 1024 * 1024 - strlen($png));
    $created = upload($privatePlace, $token, $exactLimitImage);
    expectStatus($created, 201);
    $image = json_decode($created[1], true, 64, JSON_THROW_ON_ERROR);
    $imageUrl = $image['imageUrl'] ?? '';
    if (!is_string($imageUrl) || !str_ends_with($imageUrl, '/api/v1/images/' . ($image['id'] ?? ''))) {
        throw new RuntimeException('Upload response did not contain the image URL.');
    }
    expectStatus(request('GET', $imageUrl), 401);
    expectStatus(request('GET', $imageUrl, $otherToken), 404);
    $download = request('GET', $imageUrl, $token);
    expectStatus($download, 200);
    if ($download[1] !== $exactLimitImage || !in_array('Content-Type: image/png', $download[2], true)) {
        throw new RuntimeException('Downloaded image differs from the original.');
    }
    $details = request('GET', '/api/v1/places/' . $privatePlace, $token);
    expectStatus($details, 200);
    $place = json_decode($details[1], true, 64, JSON_THROW_ON_ERROR);
    if (($place['images'][0]['imageUrl'] ?? null) !== $imageUrl || ($place['images'][0]['caption'] ?? null) !== 'Test caption') {
        throw new RuntimeException('Place details do not contain the uploaded image.');
    }

    $public = upload($publicPlace, $token, $png);
    expectStatus($public, 201);
    $publicImage = json_decode($public[1], true, 64, JSON_THROW_ON_ERROR);
    expectStatus(request('GET', $publicImage['imageUrl']), 401);
    expectStatus(request('GET', $publicImage['imageUrl'], $otherToken), 404);
    expectStatus(request('GET', $publicImage['imageUrl'], $token), 200);

    $formats = [
        'image/jpeg' => '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAABgf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCLAGVxf//Z',
        'image/webp' => 'UklGRjwAAABXRUJQVlA4IDAAAADQAQCdASoBAAEAAUAmJaACdLoB+AADsAD+8ut//NgVzXPv9//S4P0uD9Lg/9KQAAA=',
    ];
    foreach ($formats as $mime => $encoded) {
        $bytes = base64_decode($encoded, true);
        if ($bytes === false) {
            throw new RuntimeException('Invalid test image fixture.');
        }
        $result = upload($publicPlace, $token, $bytes, 'application/octet-stream');
        expectStatus($result, 201);
        $resultImage = json_decode($result[1], true, 64, JSON_THROW_ON_ERROR);
        $download = request('GET', $resultImage['imageUrl'], $token);
        expectStatus($download, 200);
        if ($download[1] !== $bytes || !in_array('Content-Type: ' . $mime, $download[2], true)) {
            throw new RuntimeException('Incorrect bytes or MIME type for ' . $mime);
        }
    }

    $legacy = request('POST', '/api/v1/places/' . $publicPlace . '/images', $token,
        '{"imageUrl":"https://example.com/image.jpg","caption":"Legacy"}', 'application/json');
    expectStatus($legacy, 400);
    echo "Image upload integration tests passed.\n";
} finally {
    $select = $db->prepare(
        'SELECT i.id FROM place_images i JOIN places p ON p.id = i.place_id
         WHERE p.owner_id = ? AND i.image_url = CONCAT(?, i.id)'
    );
    $select->execute([$owner, 'local:']);
    foreach ($select->fetchAll() as $row) {
        $path = dirname(__DIR__, 2) . '/storage/images/' . $owner . '/' . $row['id'];
        if (is_file($path) && !unlink($path)) {
            throw new RuntimeException('Could not clean up test image.');
        }
    }
    deleteTestGroup($db, $group);
    deleteTestGroup($db, $otherGroup);
    $deletePlaces = $db->prepare('DELETE FROM places WHERE owner_id = ?');
    $deletePlaces->execute([$owner]);
    $deleteUsers = $db->prepare('DELETE FROM users WHERE id IN (?, ?)');
    $deleteUsers->execute([$owner, $other]);
}
