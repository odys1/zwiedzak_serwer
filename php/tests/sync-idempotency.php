<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Jwt.php';
require_once __DIR__ . '/group-fixtures.php';

function syncTestRequest(string $method, string $path, string $token, string $group, string $body, string $type, string $key): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", [
            'Authorization: Bearer ' . $token,
            'X-Group-Id: ' . $group,
            'Idempotency-Key: ' . $key,
            'Content-Type: ' . $type,
        ]),
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $content = file_get_contents('http://127.0.0.1:3000' . $path, false, $context);
    if ($content === false || !preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match)) {
        throw new RuntimeException('Request failed: ' . $path);
    }
    return [(int) $match[1], json_decode($content, true, 64, JSON_THROW_ON_ERROR)];
}

function syncTestCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function syncTestConcurrentVisits(
    string $path,
    string $token,
    array $groups,
    array $keys,
    string $body = '{"status":"visited"}'
): array
{
    $sockets = [];
    try {
        foreach ($groups as $group) {
            $socket = stream_socket_client('tcp://127.0.0.1:3000', $errno, $error, 10);
            if ($socket === false) {
                throw new RuntimeException("Could not connect: $error");
            }
            stream_set_timeout($socket, 30);
            $sockets[] = $socket;
        }
        foreach ($sockets as $index => $socket) {
            $request = "PUT $path HTTP/1.1\r\nHost: localhost\r\n"
                . "Authorization: Bearer $token\r\nX-Group-Id: {$groups[$index]}\r\nIdempotency-Key: {$keys[$index]}\r\n"
                . "Content-Type: application/json\r\nContent-Length: " . strlen($body)
                . "\r\nConnection: close\r\n\r\n" . $body;
            if (fwrite($socket, $request) !== strlen($request)) {
                throw new RuntimeException('Could not send concurrent request.');
            }
        }
        $responses = [];
        foreach ($sockets as $socket) {
            $raw = stream_get_contents($socket);
            if ($raw === false || !str_contains($raw, "\r\n\r\n")) {
                throw new RuntimeException('Could not read concurrent response.');
            }
            [$headers, $content] = explode("\r\n\r\n", $raw, 2);
            if (!preg_match('/^HTTP\/\S+ (\d{3})/', $headers, $match)) {
                throw new RuntimeException('Invalid concurrent response.');
            }
            $responses[] = [(int) $match[1], json_decode($content, true, 64, JSON_THROW_ON_ERROR)];
        }
        return $responses;
    } finally {
        foreach ($sockets as $socket) {
            fclose($socket);
        }
    }
}

$config = Config::load();
$db = Database::connect($config);
$user = $db->query('SELECT UUID()')->fetchColumn();
$place = $db->query('SELECT UUID()')->fetchColumn();
$group = null;
$otherGroup = null;
$outsiderGroup = null;
$outsider = $db->query('SELECT UUID()')->fetchColumn();
$imageId = null;
$createdPlace = null;
$token = Jwt::issue($user, 'user', $config['jwt_secret']);

try {
    $db->prepare('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)')
        ->execute([$user, $user . '@example.invalid', 'test']);
    $group = createTestGroup($db, $user);
    $otherGroup = createTestGroup($db, $user);
    $db->prepare('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)')
        ->execute([$outsider, $outsider . '@example.invalid', 'test']);
    $outsiderGroup = createTestGroup($db, $outsider);
    $db->prepare("INSERT INTO places
        (id, owner_id, name, normalized_name, category, latitude, longitude, visibility, status)
        VALUES (?, ?, 'Sync test', 'sync test', 'zamek', 50, 15, 'public', 'approved')")
        ->execute([$place, $user]);

    $capabilities = syncTestRequest(
        'GET', '/api/v1/sync/capabilities', $token, $group, '', 'application/json',
        $db->query('SELECT UUID()')->fetchColumn()
    );
    syncTestCheck($capabilities === [200, [
        'version' => 1,
        'idempotency' => true,
        'conflictDetection' => true,
        'offlineVisitTime' => true,
    ]], 'Synchronization capabilities were not advertised.');
    $unauthorized = syncTestRequest(
        'GET', '/api/v1/sync/capabilities', 'invalid', $group, '', 'application/json',
        $db->query('SELECT UUID()')->fetchColumn()
    );
    syncTestCheck($unauthorized[0] === 401, 'Synchronization capabilities did not require authentication.');

    $createKey = $db->query('SELECT UUID()')->fetchColumn();
    $createBody = '{"name":"Sync created","category":"zamek","latitude":40,"longitude":4,'
        . '"visited":true,"visitedAt":"2020-03-20T14:30:45.123Z"}';
    $invalidCreate = syncTestRequest(
        'POST', '/api/v1/places', $token, $group,
        str_replace('"zamek"', '"missing-category"', $createBody), 'application/json', $createKey
    );
    syncTestCheck($invalidCreate[0] === 400, 'Invalid place creation was accepted.');
    $created = syncTestRequest('POST', '/api/v1/places', $token, $group, $createBody, 'application/json', $createKey);
    syncTestCheck($created[0] === 201, 'Place creation failed.');
    syncTestCheck($created[1]['lastVisitedAt'] === '2020-03-20T14:30:45.123000Z', 'Offline creation lost its visit time.');
    $createdPlace = $created[1]['id'];
    $repeatedCreate = syncTestRequest('POST', '/api/v1/places', $token, $group, $createBody, 'application/json', $createKey);
    syncTestCheck($repeatedCreate === $created, 'Place retry did not replay the original response.');
    $differentGroup = syncTestRequest('POST', '/api/v1/places', $token, $otherGroup, $createBody, 'application/json', $createKey);
    syncTestCheck($differentGroup[0] === 409, 'Operation key was reused for a different group.');
    $count = $db->prepare('SELECT COUNT(*) FROM place_visits WHERE user_id = ? AND place_id = ?');
    $count->execute([$user, $createdPlace]);
    syncTestCheck((int) $count->fetchColumn() === 1, 'Place retry duplicated its visit.');
    $editVisitKey = $db->query('SELECT UUID()')->fetchColumn();
    $editVisit = syncTestRequest(
        'PATCH', "/api/v1/places/$createdPlace", $token, $group,
        '{"visited":true,"visitedAt":"2019-01-02T03:04:05Z","syncBase":{"visitStatus":"visited","visitCount":1}}',
        'application/json', $editVisitKey
    );
    syncTestCheck($editVisit[0] === 200 && $editVisit[1]['lastVisitedAt'] === '2020-03-20T14:30:45.123000Z',
        'Offline edit changed the latest visit time incorrectly.');
    $pastVisit = $db->prepare('SELECT COUNT(*) FROM place_visits WHERE user_id = ? AND place_id = ? AND visited_at = ?');
    $pastVisit->execute([$user, $createdPlace, '2019-01-02 03:04:05.000000']);
    syncTestCheck((int) $pastVisit->fetchColumn() === 1, 'Offline edit lost its visit time.');
    $invalidEditVisit = syncTestRequest(
        'PATCH', "/api/v1/places/$createdPlace", $token, $group,
        '{"visitStatus":"avoid","visitedAt":"2019-01-02T03:04:05Z"}', 'application/json',
        $db->query('SELECT UUID()')->fetchColumn()
    );
    syncTestCheck($invalidEditVisit[0] === 400, 'A status-only change accepted a visit date.');

    $editKey = $db->query('SELECT UUID()')->fetchColumn();
    $editPath = "/api/v1/places/$place";
    $editBody = '{"name":"Edited sync test","visited":true}';
    $edit = syncTestRequest('PATCH', $editPath, $token, $group, $editBody, 'application/json', $editKey);
    $repeatedEdit = syncTestRequest('PATCH', $editPath, $token, $group, $editBody, 'application/json', $editKey);
    syncTestCheck($edit[0] === 200 && $repeatedEdit === $edit, 'Edit retry did not replay the original response.');
    $count->execute([$user, $place]);
    syncTestCheck((int) $count->fetchColumn() === 1, 'Edit retry duplicated its visit.');

    $ratingKey = $db->query('SELECT UUID()')->fetchColumn();
    $ratingPath = "/api/v1/places/$place/ratings";
    $rating = syncTestRequest('POST', $ratingPath, $token, $group, '{"score":5}', 'application/json', $ratingKey);
    $newRatingKey = $db->query('SELECT UUID()')->fetchColumn();
    $newRating = syncTestRequest('POST', $ratingPath, $token, $group, '{"score":2}', 'application/json', $newRatingKey);
    $repeatedRating = syncTestRequest('POST', $ratingPath, $token, $group, '{"score":5}', 'application/json', $ratingKey);
    syncTestCheck($rating[0] === 200 && $newRating[0] === 200 && $rating === $repeatedRating, 'Rating retry failed.');
    $score = $db->prepare('SELECT score FROM place_ratings WHERE user_id = ? AND place_id = ?');
    $score->execute([$user, $place]);
    syncTestCheck((int) $score->fetchColumn() === 2, 'Rating retry overwrote a newer rating.');

    $visitKey = $db->query('SELECT UUID()')->fetchColumn();
    $visitPath = "/api/v1/places/$place/me";
    $first = syncTestRequest('PUT', $visitPath, $token, $group, '{"status":"visited"}', 'application/json', $visitKey);
    $repeat = syncTestRequest('PUT', $visitPath, $token, $group, '{"status":"visited"}', 'application/json', $visitKey);
    syncTestCheck($first[0] === 200 && $repeat === $first, 'Visit retry did not replay the original response.');
    $count = $db->prepare('SELECT COUNT(*) FROM place_visits WHERE user_id = ? AND place_id = ?');
    $count->execute([$user, $place]);
    syncTestCheck((int) $count->fetchColumn() === 2, 'Visit retry added a duplicate.');
    $mismatch = syncTestRequest('PUT', $visitPath, $token, $group, '{"status":"avoid"}', 'application/json', $visitKey);
    syncTestCheck($mismatch[0] === 409 && $mismatch[1]['error'] === 'IDEMPOTENCY_KEY_REUSED', 'Reused key accepted changed visit.');
    $invalid = syncTestRequest('PUT', $visitPath, $token, $group, '{"status":"visited"}', 'application/json', 'invalid');
    syncTestCheck($invalid[0] === 400 && $invalid[1]['error'] === 'INVALID_IDEMPOTENCY_KEY', 'Invalid key was accepted.');
    $concurrentKey = $db->query('SELECT UUID()')->fetchColumn();
    [$concurrentFirst, $concurrentSecond] = syncTestConcurrentVisits(
        $visitPath, $token, [$group, $group], [$concurrentKey, $concurrentKey]
    );
    syncTestCheck($concurrentFirst[0] === 200 && $concurrentFirst === $concurrentSecond, 'Concurrent retries differ.');
    $count->execute([$user, $place]);
    syncTestCheck((int) $count->fetchColumn() === 3, 'Concurrent retries added duplicate visits.');
    $differentGroupKey = $db->query('SELECT UUID()')->fetchColumn();
    $differentGroupResponses = syncTestConcurrentVisits(
        $visitPath, $token, [$group, $otherGroup], [$differentGroupKey, $differentGroupKey]
    );
    $statuses = array_column($differentGroupResponses, 0);
    sort($statuses);
    syncTestCheck($statuses === [200, 409], 'Concurrent key reuse across groups was not rejected.');
    $count->execute([$user, $place]);
    syncTestCheck((int) $count->fetchColumn() === 4, 'Concurrent key reuse across groups added duplicate visits.');

    $readKey = $db->query('SELECT UUID()')->fetchColumn();
    $details = syncTestRequest('GET', "/api/v1/places/$place", $token, $group, '', 'application/json', $readKey);
    syncTestCheck($details[0] === 200 && $details[1]['visitCount'] === 4 && $details[1]['myRating'] === 2,
        'Place details omitted the synchronization baseline.');
    $outsiderToken = Jwt::issue($outsider, 'user', $config['jwt_secret']);
    $outsiderDetails = syncTestRequest(
        'GET', "/api/v1/places/$place", $outsiderToken, $outsiderGroup, '', 'application/json', $readKey
    );
    syncTestCheck($outsiderDetails[0] === 200 && $outsiderDetails[1]['visitCount'] === 0
        && $outsiderDetails[1]['myRating'] === null, 'Synchronization baseline leaked another user’s data.');
    $anonymous = file_get_contents('http://127.0.0.1:3000/api/v1/places/' . $place);
    if ($anonymous === false) {
        throw new RuntimeException('Anonymous details request failed.');
    }
    $anonymousDetails = json_decode($anonymous, true, 64, JSON_THROW_ON_ERROR);
    syncTestCheck($anonymousDetails['visitCount'] === null && $anonymousDetails['myRating'] === null,
        'Anonymous details leaked a synchronization baseline.');
    foreach (['/api/v1/places/catalog', '/api/v1/me/places'] as $path) {
        $list = syncTestRequest('GET', $path, $token, $group, '', 'application/json', $readKey);
        $places = array_column($list[1]['items'], null, 'id');
        syncTestCheck($list[0] === 200 && $places[$place]['visitCount'] === 4 && $places[$place]['myRating'] === 2,
            'Catalog omitted the synchronization baseline.');
    }

    $onlineEditKey = $db->query('SELECT UUID()')->fetchColumn();
    $onlineEdit = syncTestRequest(
        'PATCH', $editPath, $token, $otherGroup, '{"name":"From another device"}', 'application/json', $onlineEditKey
    );
    syncTestCheck($onlineEdit[0] === 200, 'Online edit failed.');
    $offlineEditKey = $db->query('SELECT UUID()')->fetchColumn();
    $offlineEdit = '{"name":"Offline edit","syncBase":{"name":"Edited sync test"}}';
    $editConflict = syncTestRequest('PATCH', $editPath, $token, $group, $offlineEdit, 'application/json', $offlineEditKey);
    syncTestCheck($editConflict[0] === 409 && $editConflict[1]['error'] === 'SYNC_CONFLICT'
        && $editConflict[1]['conflicts']['name']['current'] === 'From another device', 'Stale edit was not rejected.');
    $mixedConflictKey = $db->query('SELECT UUID()')->fetchColumn();
    $mixedConflict = syncTestRequest(
        'PATCH', $editPath, $token, $group,
        '{"name":"Offline edit","visited":true,"syncBase":{"name":"Edited sync test","visitStatus":"visited","visitCount":4}}',
        'application/json', $mixedConflictKey
    );
    syncTestCheck($mixedConflict[0] === 409 && $mixedConflict[1]['error'] === 'SYNC_CONFLICT',
        'A conflicting edit containing a visit was accepted.');
    $count->execute([$user, $place]);
    syncTestCheck((int) $count->fetchColumn() === 4, 'Conflicting edit recorded a visit.');
    $invalidBase = syncTestRequest(
        'PATCH', $editPath, $token, $group, '{"name":"Offline edit","syncBase":{}}',
        'application/json', $mixedConflictKey
    );
    syncTestCheck($invalidBase[0] === 400, 'Incomplete synchronization baseline was accepted.');
    $baseOnly = syncTestRequest(
        'PATCH', $editPath, $token, $group, '{"syncBase":{}}', 'application/json', $mixedConflictKey
    );
    syncTestCheck($baseOnly[0] === 400, 'A synchronization baseline without changes was accepted.');
    $resolvedEdit = syncTestRequest(
        'PATCH', $editPath, $token, $group,
        '{"name":"Offline edit","syncBase":{"name":"From another device"}}', 'application/json', $offlineEditKey
    );
    syncTestCheck($resolvedEdit[0] === 200, 'Resolved edit was not saved.');

    $onlineVisitKey = $db->query('SELECT UUID()')->fetchColumn();
    $onlineVisit = syncTestRequest('PUT', $visitPath, $token, $otherGroup, '{"status":"visited"}', 'application/json', $onlineVisitKey);
    syncTestCheck($onlineVisit[0] === 200, 'Online visit failed.');
    $offlineVisitKey = $db->query('SELECT UUID()')->fetchColumn();
    $staleVisitBody = '{"status":"visited","visitedAt":"2020-03-20T14:30:45.123Z",'
        . '"syncBase":{"visitStatus":"visited","visitCount":4}}';
    $visitConflict = syncTestRequest('PUT', $visitPath, $token, $group, $staleVisitBody, 'application/json', $offlineVisitKey);
    syncTestCheck($visitConflict[0] === 409 && $visitConflict[1]['error'] === 'SYNC_CONFLICT'
        && $visitConflict[1]['conflicts']['visitCount']['current'] === 5, 'Stale visit was not rejected.');
    $resolvedVisitBody = str_replace('"visitCount":4', '"visitCount":5', $staleVisitBody);
    $resolvedVisit = syncTestRequest('PUT', $visitPath, $token, $group, $resolvedVisitBody, 'application/json', $offlineVisitKey);
    $repeatResolvedVisit = syncTestRequest('PUT', $visitPath, $token, $group, $resolvedVisitBody, 'application/json', $offlineVisitKey);
    syncTestCheck($resolvedVisit[0] === 200 && $repeatResolvedVisit === $resolvedVisit, 'Resolved visit retry failed.');
    $savedDate = $db->prepare("SELECT COUNT(*) FROM place_visits WHERE user_id = ? AND place_id = ? AND visited_at = ?");
    $savedDate->execute([$user, $place, '2020-03-20 14:30:45.123000']);
    syncTestCheck((int) $savedDate->fetchColumn() === 1, 'Offline visit time was not preserved exactly once.');

    $concurrentBase = '{"status":"visited","syncBase":{"visitStatus":"visited","visitCount":6}}';
    $parallelKeys = [$db->query('SELECT UUID()')->fetchColumn(), $db->query('SELECT UUID()')->fetchColumn()];
    $parallel = syncTestConcurrentVisits($visitPath, $token, [$group, $otherGroup], $parallelKeys, $concurrentBase);
    $parallelStatuses = array_column($parallel, 0);
    sort($parallelStatuses);
    syncTestCheck($parallelStatuses === [200, 409], 'Concurrent changes based on the same visit snapshot did not conflict.');
    $count->execute([$user, $place]);
    syncTestCheck((int) $count->fetchColumn() === 7, 'Concurrent stale visit was saved.');

    $invalidDateKey = $db->query('SELECT UUID()')->fetchColumn();
    $invalidDate = syncTestRequest(
        'PUT', $visitPath, $token, $group, '{"status":"visited","visitedAt":"2024-02-30T12:00:00Z"}',
        'application/json', $invalidDateKey
    );
    syncTestCheck($invalidDate[0] === 400, 'Invalid offline visit date was accepted.');
    $plannedDate = syncTestRequest(
        'PUT', $visitPath, $token, $group, '{"status":"planned","visitedAt":"2020-01-01T00:00:00Z"}',
        'application/json', $invalidDateKey
    );
    syncTestCheck($plannedDate[0] === 400, 'A planned status accepted a visit date.');

    $onlineRatingKey = $db->query('SELECT UUID()')->fetchColumn();
    $onlineRating = syncTestRequest('POST', $ratingPath, $token, $otherGroup, '{"score":4}', 'application/json', $onlineRatingKey);
    syncTestCheck($onlineRating[0] === 200, 'Online rating failed.');
    $offlineRatingKey = $db->query('SELECT UUID()')->fetchColumn();
    $ratingConflict = syncTestRequest(
        'POST', $ratingPath, $token, $group, '{"score":3,"syncBase":{"myRating":2}}', 'application/json', $offlineRatingKey
    );
    syncTestCheck($ratingConflict[0] === 409 && $ratingConflict[1]['error'] === 'SYNC_CONFLICT'
        && $ratingConflict[1]['conflicts']['myRating']['current'] === 4, 'Stale rating was not rejected.');
    $resolvedRating = syncTestRequest(
        'POST', $ratingPath, $token, $group, '{"score":3,"syncBase":{"myRating":4}}', 'application/json', $offlineRatingKey
    );
    syncTestCheck($resolvedRating[0] === 200, 'Resolved rating failed.');

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/a9sAAAAASUVORK5CYII=', true);
    if ($png === false) {
        throw new RuntimeException('Invalid fixture.');
    }
    $boundary = 'test-boundary';
    $imageBody = "--$boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"photo.png\"\r\n"
        . "Content-Type: image/png\r\n\r\n$png\r\n--$boundary--\r\n";
    $imageKey = $db->query('SELECT UUID()')->fetchColumn();
    $imagePath = "/api/v1/places/$place/images";
    $type = "multipart/form-data; boundary=$boundary";
    $image = syncTestRequest('POST', $imagePath, $token, $group, $imageBody, $type, $imageKey);
    syncTestCheck($image[0] === 201, 'Image upload failed.');
    $imageId = $image[1]['id'];
    $secondBoundary = 'different-boundary';
    $repeatedImage = syncTestRequest(
        'POST', $imagePath, $token, $group, str_replace($boundary, $secondBoundary, $imageBody),
        "multipart/form-data; boundary=$secondBoundary", $imageKey
    );
    syncTestCheck($repeatedImage === $image, 'Image retry did not replay the original response.');
    $count = $db->prepare('SELECT COUNT(*) FROM place_images WHERE place_id = ?');
    $count->execute([$place]);
    syncTestCheck((int) $count->fetchColumn() === 1, 'Image retry added a duplicate.');
    $changedBody = str_replace("--$boundary--", "--$boundary\r\nContent-Disposition: form-data; name=\"caption\"\r\n\r\nchanged\r\n--$boundary--", $imageBody);
    $changed = syncTestRequest('POST', $imagePath, $token, $group, $changedBody, $type, $imageKey);
    syncTestCheck($changed[0] === 409 && $changed[1]['error'] === 'IDEMPOTENCY_KEY_REUSED', 'Reused key accepted changed image.');
    $db->prepare('DELETE FROM group_members WHERE group_id = ? AND user_id = ?')->execute([$group, $user]);
    $denied = syncTestRequest('POST', $imagePath, $token, $group, $imageBody, $type, $imageKey);
    syncTestCheck($denied[0] === 403, 'A removed member could replay a group operation.');
    echo "Synchronization idempotency tests passed.\n";
} finally {
    if ($imageId !== null) {
        $file = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images'
            . DIRECTORY_SEPARATOR . $user . DIRECTORY_SEPARATOR . $imageId;
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException('Could not clean up image.');
        }
    }
    deleteTestGroup($db, $group);
    deleteTestGroup($db, $otherGroup);
    deleteTestGroup($db, $outsiderGroup);
    if ($createdPlace !== null) {
        $db->prepare('DELETE FROM places WHERE id = ?')->execute([$createdPlace]);
    }
    $db->prepare('DELETE FROM places WHERE id = ?')->execute([$place]);
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$user]);
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$outsider]);
}
