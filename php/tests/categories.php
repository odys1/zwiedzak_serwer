<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Jwt.php';
require_once __DIR__ . '/group-fixtures.php';

function categoryTestRequest(string $method, string $path, ?string $token = null, ?array $body = null): array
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
        throw new RuntimeException('Category API request failed.');
    }
    return [(int) $match[1], json_decode($response, true, 64, JSON_THROW_ON_ERROR)];
}

function expectCategoryStatus(array $result, int $status): array
{
    if ($result[0] !== $status) {
        throw new RuntimeException('Expected HTTP ' . $status . ', got ' . $result[0] . ': ' . json_encode($result[1]));
    }
    return $result[1];
}

$config = Config::load();
$db = Database::connect($config);
$unique = bin2hex(random_bytes(16));
$owner = substr($unique, 0, 8) . '-' . substr($unique, 8, 4) . '-' . substr($unique, 12, 4) . '-'
    . substr($unique, 16, 4) . '-' . substr($unique, 20, 12);
$code = 'category_test_' . $unique;
$legacyCode = 'legacy_test_' . $unique;
$historicalCode = 'history_test_' . $unique;
$token = Jwt::issue($owner, 'user', $config['jwt_secret']);
$adminId = $db->query('SELECT UUID()')->fetchColumn();
$adminToken = Jwt::issue($adminId, 'user', $config['jwt_secret']);
$formerAdminToken = Jwt::issue($adminId, 'admin', $config['jwt_secret']);
$forgedRoleToken = Jwt::issue($owner, 'admin', $config['jwt_secret']);
$group = null;
$newCode = null;
$childCode = null;

try {
    $insertUser = $db->prepare('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)');
    $insertUser->execute([$owner, $owner . '@example.invalid', 'test']);
    $db->prepare("INSERT INTO users (id, email, password_hash, role) VALUES (?, ?, ?, 'admin')")
        ->execute([$adminId, $adminId . '@example.invalid', 'test']);
    try {
        $db->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$owner]);
        throw new RuntimeException('A second administrator was accepted.');
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) !== 1062) throw $error;
    }
    $group = createTestGroup($db, $owner);
    $GLOBALS['testGroups'][$token] = $group;
    $insertPlace = $db->prepare(
        'INSERT INTO places (id, owner_id, name, normalized_name, category, latitude, longitude, visibility, status)
         VALUES (UUID(), ?, ?, ?, ?, 50, 15, ?, ?)'
    );
    $db->prepare('INSERT INTO place_categories (code, name) VALUES (?, ?)')->execute([$legacyCode, $legacyCode]);
    $insertPlace->execute([$owner, 'Category test', 'category test', $legacyCode, 'private', 'approved']);
    $category = $db->prepare('SELECT name FROM place_categories WHERE code = ?');
    $category->execute([$legacyCode]);
    if ($category->fetchColumn() !== $legacyCode) {
        throw new RuntimeException('Migration did not preserve an existing place category.');
    }
    $rename = $db->prepare('UPDATE place_categories SET name = ? WHERE code = ?');
    $rename->execute(['Własna nazwa', $legacyCode]);
    $category->execute([$legacyCode]);
    if ($category->fetchColumn() !== 'Własna nazwa') {
        throw new RuntimeException('Repeated migration overwrote a customized category name.');
    }

    $insertCategory = $db->prepare('INSERT INTO place_categories (code, name) VALUES (?, ?)');
    $insertCategory->execute([$code, 'Kategoria testowa']);
    $result = expectCategoryStatus(categoryTestRequest('GET', '/api/v1/categories'), 200);
    $categories = array_column($result['items'] ?? [], 'name', 'code');
    if (($categories[$code] ?? null) !== 'Kategoria testowa' ||
        ($categories[$legacyCode] ?? null) !== 'Własna nazwa' ||
        ($categories['inne'] ?? null) !== 'Inne') {
        throw new RuntimeException('Category endpoint did not return the database categories.');
    }
    $items = $result['items'];
    if (($items[count($items) - 1]['code'] ?? null) !== 'inne') {
        throw new RuntimeException('The other category was not listed last.');
    }

    $place = [
        'name' => 'Category test place',
        'category' => $code,
        'latitude' => 50,
        'longitude' => 15,
        'visibility' => 'public',
        'confirmDistinct' => true,
    ];
    $created = expectCategoryStatus(categoryTestRequest('POST', '/api/v1/places', $token, $place), 201);
    $details = expectCategoryStatus(categoryTestRequest('GET', '/api/v1/places/' . $created['id'], $token), 200);
    if (($details['category'] ?? null) !== $code) {
        throw new RuntimeException('Selected category did not round-trip.');
    }
    $place['category'] = 'not_in_category_list';
    expectCategoryStatus(categoryTestRequest('POST', '/api/v1/places', $token, $place), 400);
    expectCategoryStatus(categoryTestRequest('PATCH', '/api/v1/places/' . $created['id'], $token, ['category' => 'not_in_category_list']), 400);
    $place['category'] = '';
    expectCategoryStatus(categoryTestRequest('POST', '/api/v1/places', $token, $place), 400);

    expectCategoryStatus(categoryTestRequest('POST', '/api/v1/admin/categories', null, ['name' => 'Test']), 401);
    expectCategoryStatus(categoryTestRequest('POST', '/api/v1/admin/categories', $adminToken, ['name' => ' ']), 400);
    expectCategoryStatus(categoryTestRequest('POST', '/api/v1/admin/categories', $forgedRoleToken, ['name' => 'Test']), 403);
    expectCategoryStatus(categoryTestRequest('PATCH', '/api/v1/admin/categories/' . $code, $token, ['name' => 'Test']), 403);
    expectCategoryStatus(categoryTestRequest('DELETE', '/api/v1/admin/categories/' . $code, $token), 403);
    $role = expectCategoryStatus(categoryTestRequest('GET', '/api/v1/me', $adminToken), 200);
    if ($role['role'] !== 'admin') {
        throw new RuntimeException('Current database role was not returned.');
    }
    $new = expectCategoryStatus(categoryTestRequest('POST', '/api/v1/admin/categories', $adminToken, ['name' => 'Muzeum']), 201);
    $newCode = $new['code'];
    if (($new['parentCode'] ?? null) !== null) {
        throw new RuntimeException('Root category unexpectedly has a parent.');
    }
    expectCategoryStatus(categoryTestRequest('POST', '/api/v1/admin/categories', $token, [
        'name' => 'Podkategoria', 'parentCode' => $newCode,
    ]), 403);
    expectCategoryStatus(categoryTestRequest('POST', '/api/v1/admin/categories', $adminToken, [
        'name' => 'Podkategoria', 'parentCode' => 'missing_parent',
    ]), 400);
    $child = expectCategoryStatus(categoryTestRequest('POST', '/api/v1/admin/categories', $adminToken, [
        'name' => 'Podkategoria', 'parentCode' => $newCode,
    ]), 201);
    $childCode = $child['code'];
    if (($child['parentCode'] ?? null) !== $newCode) {
        throw new RuntimeException('Subcategory parent was not returned.');
    }
    expectCategoryStatus(categoryTestRequest('POST', '/api/v1/admin/categories', $adminToken, [
        'name' => 'Third level', 'parentCode' => $childCode,
    ]), 400);
    expectCategoryStatus(categoryTestRequest('DELETE', '/api/v1/admin/categories/' . $newCode, $adminToken), 409);
    $listed = expectCategoryStatus(categoryTestRequest('GET', '/api/v1/categories'), 200);
    $listedByCode = array_column($listed['items'], null, 'code');
    if (($listedByCode[$childCode]['parentCode'] ?? null) !== $newCode) {
        throw new RuntimeException('Subcategory parent was not listed.');
    }
    expectCategoryStatus(categoryTestRequest('PATCH', '/api/v1/places/' . $created['id'], $token, [
        'category' => $childCode,
    ]), 200);
    $details = expectCategoryStatus(categoryTestRequest('GET', '/api/v1/places/' . $created['id'], $token), 200);
    if (($details['category'] ?? null) !== $childCode) {
        throw new RuntimeException('Subcategory did not round-trip.');
    }
    expectCategoryStatus(categoryTestRequest('DELETE', '/api/v1/admin/categories/' . $childCode, $adminToken), 409);
    expectCategoryStatus(categoryTestRequest('PATCH', '/api/v1/places/' . $created['id'], $token, [
        'category' => $code,
    ]), 200);
    expectCategoryStatus(categoryTestRequest('DELETE', '/api/v1/admin/categories/' . $childCode, $adminToken), 200);
    $childCode = null;
    expectCategoryStatus(categoryTestRequest('PATCH', '/api/v1/admin/categories/' . $newCode, $adminToken, ['name' => 'Galeria']), 200);
    $listed = expectCategoryStatus(categoryTestRequest('GET', '/api/v1/categories'), 200);
    if ((array_column($listed['items'], 'name', 'code')[$newCode] ?? null) !== 'Galeria') {
        throw new RuntimeException('Renamed category was not visible globally.');
    }
    expectCategoryStatus(categoryTestRequest('DELETE', '/api/v1/admin/categories/' . $code, $adminToken), 409);
    expectCategoryStatus(categoryTestRequest('DELETE', '/api/v1/admin/categories/' . $legacyCode, $adminToken), 409);
    $insertCategory->execute([$historicalCode, 'Dawna kategoria']);
    $db->prepare("INSERT INTO place_personal_data
        (user_id, place_id, name, category, latitude, longitude, has_accommodation, has_food)
        VALUES (?, ?, 'Dawne dane', ?, 50, 15, 0, 0)")
        ->execute([$owner, $created['id'], $historicalCode]);
    expectCategoryStatus(categoryTestRequest('DELETE', '/api/v1/admin/categories/' . $historicalCode, $adminToken), 409);
    expectCategoryStatus(categoryTestRequest('DELETE', '/api/v1/admin/categories/' . $newCode, $adminToken), 200);
    expectCategoryStatus(categoryTestRequest('DELETE', '/api/v1/admin/categories/' . $newCode, $adminToken), 404);
    $db->prepare("UPDATE users SET role = 'user' WHERE id = ?")->execute([$adminId]);
    expectCategoryStatus(categoryTestRequest('POST', '/api/v1/admin/categories', $formerAdminToken, ['name' => 'Test']), 403);
    echo "Category integration tests passed.\n";
} finally {
    deleteTestGroup($db, $group);
    $deletePlaces = $db->prepare('DELETE FROM places WHERE owner_id = ?');
    $deletePlaces->execute([$owner]);
    $deleteUser = $db->prepare('DELETE FROM users WHERE id = ?');
    $deleteUser->execute([$owner]);
    $deleteUser->execute([$adminId]);
    if ($childCode !== null) {
        $db->prepare('DELETE FROM place_categories WHERE code = ?')->execute([$childCode]);
    }
    $deleteCategories = $db->prepare('DELETE FROM place_categories WHERE code IN (?, ?, ?, ?)');
    $deleteCategories->execute([$code, $legacyCode, $historicalCode, $newCode]);
}
