<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Config.php';
require_once $root . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Database.php';
require_once $root . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Jwt.php';

function groupTestUuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

function groupRequest(string $method, string $path, ?string $token = null, ?string $group = null, ?array $body = null, ?string $raw = null, string $type = 'application/json'): array
{
    $headers = ['Content-Type: ' . $type];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if ($group !== null) {
        $headers[] = 'X-Group-Id: ' . $group;
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $raw ?? ($body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR)),
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $response = file_get_contents('http://127.0.0.1:3000' . $path, false, $context);
    if ($response === false || !preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match)) {
        throw new RuntimeException('Group API request failed.');
    }
    return [(int) $match[1], $response];
}

function groupExpect(array $response, int $status): array
{
    if ($response[0] !== $status) {
        throw new RuntimeException("Expected $status, received {$response[0]}: {$response[1]}");
    }
    return json_decode($response[1], true, 64, JSON_THROW_ON_ERROR);
}

function groupCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = Config::load();
$db = Database::connect($config);
$alice = groupTestUuid();
$bob = groupTestUuid();
$outsider = groupTestUuid();
$oldPlace = groupTestUuid();
$recentPlace = groupTestUuid();
$tokens = [
    'alice' => Jwt::issue($alice, 'user', $config['jwt_secret']),
    'bob' => Jwt::issue($bob, 'user', $config['jwt_secret']),
    'outsider' => Jwt::issue($outsider, 'user', $config['jwt_secret']),
];
$uploadedId = null;
$bobImageId = null;
try {
    $insertUser = $db->prepare('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)');
    foreach ([$alice, $bob, $outsider] as $user) {
        $insertUser->execute([$user, $user . '@example.invalid', 'test']);
    }
    $db->prepare("INSERT INTO places (id, owner_id, name, normalized_name, category, latitude, longitude, visibility, status)
        VALUES (?, ?, 'Stare miejsce', 'stare miejsce', 'zamek', 50, 15, 'public', 'approved')")
        ->execute([$oldPlace, $alice]);
    foreach ([$alice => 'Dawny opis Alicji', $bob => 'Dawny opis Boba'] as $user => $description) {
        $db->prepare("INSERT INTO user_places (user_id, place_id, status) VALUES (?, ?, 'planned')")
            ->execute([$user, $oldPlace]);
        $db->prepare("INSERT INTO place_personal_data
            (user_id, place_id, name, category, latitude, longitude, description, has_accommodation, has_food)
            VALUES (?, ?, 'Stare miejsce', 'zamek', 50, 15, ?, 0, 0)")
            ->execute([$user, $oldPlace, $description]);
        $db->prepare('INSERT INTO group_legacy_places (user_id, place_id) VALUES (?, ?)')
            ->execute([$user, $oldPlace]);
    }
    $groupA = groupExpect(groupRequest('POST', '/api/v1/groups', $tokens['alice'], body: ['name' => 'A']), 201)['id'];
    $oldA = groupExpect(groupRequest('GET', '/api/v1/places/' . $oldPlace, $tokens['alice'], $groupA), 200);
    groupCheck($oldA['description'] === 'Dawny opis Alicji', 'Legacy group description was not migrated.');
    $invite = groupExpect(groupRequest('POST', "/api/v1/groups/$groupA/invitations", $tokens['alice']), 201);
    $token = substr($invite['link'], strlen('zwiedzak://invite/'));
    $preview = groupExpect(groupRequest('POST', '/api/v1/group-invitations/preview', $tokens['bob'], body: ['token' => $token]), 200);
    groupCheck($preview['id'] === $groupA, 'Wrong invitation preview.');
    groupExpect(groupRequest('POST', '/api/v1/group-invitations/accept', $tokens['bob'], body: ['token' => $token]), 200);
    groupExpect(groupRequest('POST', '/api/v1/group-invitations/accept', $tokens['outsider'], body: ['token' => $token]), 404);
    $oldBob = groupExpect(groupRequest('GET', '/api/v1/places/' . $oldPlace, $tokens['bob'], $groupA), 200);
    groupCheck($oldBob['description'] === 'Dawny opis Alicji', 'Joining imported a member’s private data.');
    $db->prepare("INSERT INTO places (id, owner_id, name, normalized_name, category, latitude, longitude, visibility, status)
        VALUES (?, ?, 'Nowe miejsce', 'nowe miejsce', 'zamek', 49, 14, 'public', 'approved')")
        ->execute([$recentPlace, $alice]);
    $db->prepare('INSERT INTO group_places (group_id, place_id, description, has_description) VALUES (?, ?, ?, 1)')
        ->execute([$groupA, $recentPlace, 'Opis tylko grupy A']);
    groupExpect(groupRequest('PUT', "/api/v1/places/$recentPlace/me", $tokens['bob'], $groupA, ['status' => 'visited']), 200);
    $groupB = groupExpect(groupRequest('POST', '/api/v1/groups', $tokens['bob'], body: ['name' => 'B']), 201)['id'];
    $check = $db->prepare('SELECT COUNT(*) FROM group_places WHERE group_id = ? AND place_id = ?');
    $check->execute([$groupB, $recentPlace]);
    groupCheck((int) $check->fetchColumn() === 0, 'New group imported a place from another group.');
    $oldB = groupExpect(groupRequest('GET', '/api/v1/places/' . $oldPlace, $tokens['bob'], $groupB), 200);
    groupCheck($oldB['description'] === 'Dawny opis Boba', 'Legacy data was not migrated to own group.');
    groupExpect(groupRequest('GET', '/api/v1/places/' . $oldPlace, $tokens['outsider'], $groupA), 403);
    groupExpect(groupRequest('POST', "/api/v1/groups/$groupA/invitations", $tokens['bob']), 403);
    groupExpect(groupRequest('GET', "/api/v1/groups/$groupA/members", $tokens['bob']), 403);
    groupCheck(count(groupExpect(groupRequest('GET', "/api/v1/groups/$groupA/members", $tokens['alice']), 200)['items']) === 2,
        'Owner cannot see group members.');
    if (($config['mail']['host'] ?? '') === '') {
        $mail = groupExpect(groupRequest('POST', "/api/v1/groups/$groupA/members/$bob/message", $tokens['alice'], body: ['message' => 'Test']), 503);
        groupCheck($mail['error'] === 'EMAIL_DELIVERY_FAILED', 'Unconfigured SMTP should report a delivery failure.');
    }
    groupExpect(groupRequest('POST', "/api/v1/groups/$groupA/members/$alice/message", $tokens['bob'], body: ['message' => 'Test']), 403);

    $new = groupExpect(groupRequest('POST', '/api/v1/places', $tokens['alice'], $groupA, [
        'name' => 'Miejsce grupowe', 'category' => 'zamek', 'latitude' => 51, 'longitude' => 16,
        'description' => 'Tajny opis grupy A', 'hasFood' => false, 'hasAccommodation' => false,
        'visited' => true, 'confirmDistinct' => true,
    ]), 201);
    $place = $new['id'];
    $aliceDetails = groupExpect(groupRequest('GET', "/api/v1/places/$place", $tokens['alice'], $groupA), 200);
    $bobDetails = groupExpect(groupRequest('GET', "/api/v1/places/$place", $tokens['bob'], $groupA), 200);
    $publicDetails = groupExpect(groupRequest('GET', "/api/v1/places/$place"), 200);
    $otherGroup = groupExpect(groupRequest('GET', "/api/v1/places/$place", $tokens['bob'], $groupB), 200);
    groupCheck($aliceDetails['description'] === 'Tajny opis grupy A' && $bobDetails['description'] === $aliceDetails['description'], 'Group description not shared.');
    groupCheck($publicDetails['description'] === null && $otherGroup['description'] === null, 'Group description leaked.');
    groupCheck($aliceDetails['visitStatus'] === 'visited' && $bobDetails['visitStatus'] === null, 'Visit status is not private.');
    $history = groupExpect(groupRequest('GET', "/api/v1/places/$place/visits", $tokens['bob'], $groupA), 200);
    groupCheck($history['items'] === [], 'Visit history leaked.');

    groupExpect(groupRequest('PATCH', "/api/v1/places/$place", $tokens['bob'], $groupA, ['description' => 'Nowszy opis']), 200);
    groupExpect(groupRequest('PATCH', "/api/v1/places/$place", $tokens['alice'], $groupA, ['hasFood' => true, 'address' => 'Publiczny adres']), 200);
    $details = groupExpect(groupRequest('GET', "/api/v1/places/$place", $tokens['bob'], $groupA), 200);
    $publicDetails = groupExpect(groupRequest('GET', "/api/v1/places/$place"), 200);
    groupCheck($details['description'] === 'Nowszy opis', 'Changing another field overwrote a newer description.');
    groupCheck($publicDetails['hasFood'] && $publicDetails['address'] === 'Publiczny adres', 'Public fields were not shared.');
    groupExpect(groupRequest('PATCH', "/api/v1/places/$place", $tokens['alice'], $groupA, ['name' => 'Nowsza nazwa']), 200);
    groupExpect(groupRequest('PATCH', "/api/v1/places/$place", $tokens['bob'], $groupA, ['addToGroup' => true]), 200);
    $publicDetails = groupExpect(groupRequest('GET', "/api/v1/places/$place"), 200);
    groupCheck($publicDetails['name'] === 'Nowsza nazwa', 'Adding to the group overwrote a newer public field.');
    groupExpect(groupRequest('PATCH', "/api/v1/places/$place", $tokens['alice'], body: ['description' => 'Brak grupy']), 400);
    groupExpect(groupRequest('PUT', "/api/v1/places/$place/me", $tokens['alice'], body: ['status' => 'visited']), 400);
    groupExpect(groupRequest('POST', "/api/v1/places/$place/ratings", $tokens['alice'], body: ['score' => 5]), 400);
    $search = groupExpect(groupRequest('GET', '/api/v1/places/search?name=Nowsza%20nazwa', $tokens['bob'], $groupA), 200);
    groupCheck(count($search['items']) === 1 && $search['items'][0]['description'] === 'Nowszy opis', 'Group search returned wrong data.');
    $nearby = groupExpect(groupRequest('GET', '/api/v1/places/nearby?lat=51&lng=16&radiusMeters=1000', $tokens['bob'], $groupA), 200);
    groupCheck(count($nearby['items']) >= 1, 'Group nearby lookup failed.');
    $mine = groupExpect(groupRequest('GET', '/api/v1/me/places', $tokens['bob'], $groupA), 200);
    groupCheck(in_array($place, array_column($mine['items'], 'id'), true), 'Group place missing from member list.');

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=', true);
    $boundary = 'test-boundary-' . bin2hex(random_bytes(8));
    $multipart = "--$boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"image.png\"\r\nContent-Type: image/png\r\n\r\n"
        . $png . "\r\n--$boundary--\r\n";
    $image = groupExpect(groupRequest('POST', "/api/v1/places/$place/images", $tokens['alice'], $groupA, raw: $multipart, type: 'multipart/form-data; boundary=' . $boundary), 201);
    $uploadedId = $image['id'];
    $details = groupExpect(groupRequest('GET', "/api/v1/places/$place", $tokens['bob'], $groupA), 200);
    groupCheck(count($details['images']) === 1, 'Group photo not visible to member.');
    groupCheck($details['images'][0]['canDelete'] === false, 'Member may not delete another member’s photo.');
    $ownerDetails = groupExpect(groupRequest('GET', "/api/v1/places/$place", $tokens['alice'], $groupA), 200);
    groupCheck($ownerDetails['images'][0]['canDelete'] === true, 'Group owner cannot delete a group photo.');
    groupExpect(groupRequest('DELETE', "/api/v1/images/$uploadedId", $tokens['bob'], $groupA), 403);
    groupExpect(groupRequest('DELETE', "/api/v1/images/$uploadedId", $tokens['bob'], $groupB), 404);
    groupExpect(groupRequest('DELETE', "/api/v1/images/$uploadedId", $tokens['outsider'], $groupA), 403);
    groupExpect(groupRequest('DELETE', "/api/v1/images/$uploadedId"), 401);
    $authorPhoto = groupExpect(groupRequest('POST', "/api/v1/places/$place/images", $tokens['bob'], $groupA, raw: $multipart, type: 'multipart/form-data; boundary=' . $boundary), 201);
    $bobDetails = groupExpect(groupRequest('GET', "/api/v1/places/$place", $tokens['bob'], $groupA), 200);
    $ownPhotos = array_values(array_filter($bobDetails['images'], fn ($item) => $item['id'] === $authorPhoto['id']));
    groupCheck(count($ownPhotos) === 1 && $ownPhotos[0]['canDelete'] === true, 'Author cannot delete own photo.');
    groupCheck(groupRequest('DELETE', '/api/v1/images/' . $authorPhoto['id'], $tokens['bob'], $groupA)[0] === 204,
        'Author could not delete photo.');
    groupCheck(groupRequest('GET', $authorPhoto['imageUrl'], $tokens['bob'], $groupA)[0] === 404,
        'Deleted photo is still available.');
    $ownerPhoto = groupExpect(groupRequest('POST', "/api/v1/places/$place/images", $tokens['bob'], $groupA, raw: $multipart, type: 'multipart/form-data; boundary=' . $boundary), 201);
    $ownerPhotoPath = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images'
        . DIRECTORY_SEPARATOR . $bob . DIRECTORY_SEPARATOR . $ownerPhoto['id'];
    groupCheck(groupRequest('DELETE', '/api/v1/images/' . $ownerPhoto['id'], $tokens['alice'], $groupA)[0] === 204,
        'Group owner could not delete another member’s photo.');
    groupCheck(!is_file($ownerPhotoPath), 'Deleted photo file remains on disk.');
    groupCheck(groupRequest('GET', $image['imageUrl'], $tokens['bob'], $groupA)[0] === 200, 'Group member cannot download photo.');
    groupCheck(groupRequest('GET', $image['imageUrl'], $tokens['bob'], $groupB)[0] === 404, 'Photo leaked into another group.');
    groupCheck(groupRequest('GET', $image['imageUrl'])[0] === 401, 'Photo accessible without authentication.');
    groupExpect(groupRequest('DELETE', "/api/v1/groups/$groupA/members/$bob", $tokens['bob']), 403);
    groupExpect(groupRequest('DELETE', "/api/v1/groups/$groupA/members/$bob", $tokens['alice']), 200);
    groupCheck(groupRequest('GET', $image['imageUrl'], $tokens['bob'], $groupA)[0] === 403, 'Removed member can still access group photo.');
    groupExpect(groupRequest('GET', "/api/v1/places/$place", $tokens['bob'], $groupA), 403);

    $duplicate = groupExpect(groupRequest('POST', '/api/v1/groups', $tokens['outsider'], body: ['name' => ' a ']), 409);
    groupCheck($duplicate['error'] === 'GROUP_NAME_TAKEN', 'Group names must be globally unique.');
    $emptyGroup = groupExpect(groupRequest('POST', '/api/v1/groups', $tokens['outsider'], body: ['name' => 'Empty']), 201)['id'];
    $empty = groupExpect(groupRequest('GET', "/api/v1/groups/$emptyGroup/contents", $tokens['outsider']), 200);
    groupCheck(!$empty['hasData'] && $empty['members'] === 0, 'Owner alone must not make a group nonempty.');
    groupExpect(groupRequest('GET', "/api/v1/groups/$emptyGroup/contents"), 401);
    $pending = groupExpect(groupRequest('POST', "/api/v1/groups/$emptyGroup/invitations", $tokens['outsider']), 201);
    $pendingToken = substr($pending['link'], strlen('zwiedzak://invite/'));
    $empty = groupExpect(groupRequest('GET', "/api/v1/groups/$emptyGroup/contents", $tokens['outsider']), 200);
    groupCheck($empty['hasData'] && $empty['invitations'] === 1, 'A pending invitation must make a group nonempty.');
    groupExpect(groupRequest('DELETE', "/api/v1/groups/$emptyGroup", $tokens['outsider']), 409);
    groupExpect(groupRequest('POST', "/api/v1/groups/$emptyGroup/clear", $tokens['outsider']), 200);
    groupExpect(groupRequest('POST', '/api/v1/group-invitations/accept', $tokens['bob'], body: ['token' => $pendingToken]), 404);
    groupCheck(groupRequest('DELETE', "/api/v1/groups/$emptyGroup", $tokens['outsider'])[0] === 204, 'Empty group deletion failed.');
    groupExpect(groupRequest('GET', "/api/v1/groups/$groupA/contents", $tokens['bob']), 403);
    groupExpect(groupRequest('POST', "/api/v1/groups/$groupA/clear", $tokens['bob']), 403);
    groupExpect(groupRequest('DELETE', "/api/v1/groups/$groupA?confirmNonEmpty=true", $tokens['bob']), 403);

    $invite = groupExpect(groupRequest('POST', "/api/v1/groups/$groupA/invitations", $tokens['alice']), 201);
    $token = substr($invite['link'], strlen('zwiedzak://invite/'));
    groupExpect(groupRequest('POST', '/api/v1/group-invitations/accept', $tokens['bob'], body: ['token' => $token]), 200);
    $unusedInvite = groupExpect(groupRequest('POST', "/api/v1/groups/$groupA/invitations", $tokens['alice']), 201);
    $unusedToken = substr($unusedInvite['link'], strlen('zwiedzak://invite/'));
    $bobImage = groupExpect(groupRequest('POST', "/api/v1/places/$place/images", $tokens['bob'], $groupA, raw: $multipart, type: 'multipart/form-data; boundary=' . $boundary), 201);
    $bobImageId = $bobImage['id'];
    $contents = groupExpect(groupRequest('GET', "/api/v1/groups/$groupA/contents", $tokens['alice']), 200);
    groupCheck($contents['hasData'] && $contents['members'] === 1 && $contents['images'] === 2 && $contents['invitations'] === 1,
        'Group content counts are incorrect.');
    groupExpect(groupRequest('DELETE', "/api/v1/groups/$groupA", $tokens['alice']), 409);
    groupExpect(groupRequest('POST', "/api/v1/groups/$groupA/clear", $tokens['alice']), 200);
    groupExpect(groupRequest('GET', "/api/v1/groups/$groupA/members", $tokens['bob']), 403);
    groupExpect(groupRequest('POST', '/api/v1/group-invitations/accept', $tokens['bob'], body: ['token' => $unusedToken]), 404);
    $details = groupExpect(groupRequest('GET', "/api/v1/places/$place", $tokens['alice'], $groupA), 200);
    groupCheck($details['description'] === 'Nowszy opis' && count($details['images']) === 1 && $details['images'][0]['id'] === $uploadedId,
        'Clearing did not preserve the owner’s place, description and photo.');
    $check->execute([$groupA, $recentPlace]);
    groupCheck((int) $check->fetchColumn() === 0, 'Clearing retained a place outside the owner’s personal list.');
    $bobPath = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images'
        . DIRECTORY_SEPARATOR . $bob . DIRECTORY_SEPARATOR . $bobImageId;
    groupCheck(!is_file($bobPath), 'Clearing did not remove the other member’s photo file.');
    groupCheck(groupRequest('DELETE', "/api/v1/groups/$groupA?confirmNonEmpty=true", $tokens['alice'])[0] === 204,
        'Confirmed deletion failed.');
    $ownerPath = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images'
        . DIRECTORY_SEPARATOR . $alice . DIRECTORY_SEPARATOR . $uploadedId;
    groupCheck(!is_file($ownerPath), 'Deleting the group did not remove the owner’s photo file.');
    $publicDetails = groupExpect(groupRequest('GET', "/api/v1/places/$place"), 200);
    groupCheck($publicDetails['id'] === $place, 'Deletion removed a public place.');
    $otherGroupDetails = groupExpect(groupRequest('GET', "/api/v1/places/$oldPlace", $tokens['bob'], $groupB), 200);
    groupCheck($otherGroupDetails['description'] === 'Dawny opis Boba', 'Deletion changed another group.');
    $history = groupExpect(groupRequest('GET', "/api/v1/places/$place/visits", $tokens['alice']), 200);
    groupCheck(count($history['items']) > 0, 'Deletion removed personal visit history.');
    $userCheck = $db->prepare('SELECT COUNT(*) FROM users WHERE id IN (?, ?)');
    $userCheck->execute([$alice, $bob]);
    groupCheck((int) $userCheck->fetchColumn() === 2, 'Deletion removed a user account.');
    $newGroup = groupExpect(groupRequest('POST', '/api/v1/groups', $tokens['alice'], body: ['name' => 'A']), 201)['id'];
    $check->execute([$newGroup, $oldPlace]);
    groupCheck((int) $check->fetchColumn() === 0, 'Deleting a group must not reimport legacy data.');
    echo "Group integration tests passed.\n";
} finally {
    foreach ([$alice, $bob, $outsider] as $user) {
        $db->prepare('DELETE FROM group_legacy_migrations WHERE user_id = ?')->execute([$user]);
        $db->prepare('DELETE FROM travel_groups WHERE owner_id = ?')->execute([$user]);
        $db->prepare('DELETE FROM place_images WHERE added_by = ?')->execute([$user]);
        $db->prepare('DELETE FROM places WHERE owner_id = ?')->execute([$user]);
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$user]);
    }
    if ($uploadedId !== null) {
        $imagePath = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images'
            . DIRECTORY_SEPARATOR . $alice . DIRECTORY_SEPARATOR . $uploadedId;
        if (is_file($imagePath) && !unlink($imagePath)) {
            throw new RuntimeException('Could not remove test image.');
        }
        if ($bobImageId !== null) {
            $imagePath = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images'
                . DIRECTORY_SEPARATOR . $bob . DIRECTORY_SEPARATOR . $bobImageId;
            if (is_file($imagePath) && !unlink($imagePath)) {
                throw new RuntimeException('Could not remove test image.');
            }
        }
    }
}
