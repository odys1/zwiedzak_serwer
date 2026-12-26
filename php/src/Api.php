<?php
declare(strict_types=1);

require_once __DIR__ . '/PlaceName.php';

final class Api
{
    private const LAST_VISITED_SQL = "DATE_FORMAT(
        (SELECT MAX(v.visited_at) FROM place_visits v WHERE v.user_id = up.user_id AND v.place_id = p.id),
        '%Y-%m-%dT%H:%i:%s.%fZ'
    )";
    private const VISIT_COUNT_SQL = '(SELECT COUNT(*) FROM place_visits v
        WHERE v.user_id = up.user_id AND v.place_id = p.id)';
    private const PERSONAL_FIELDS_SQL = "p.name,
        CASE WHEN gp.has_description = 1 THEN gp.description ELSE p.description END AS description,
        p.address, p.category, p.latitude, p.longitude,
        p.has_accommodation AS hasAccommodation, p.has_food AS hasFood";
    private const PERSONAL_IMAGE_SQL = "(SELECT i.image_url FROM place_images i
        JOIN group_images gi ON gi.image_id = i.id
        WHERE i.place_id = p.id AND gi.group_id = gp.group_id
        ORDER BY i.created_at DESC, i.id DESC LIMIT 1)";

    public function __construct(
        private readonly PDO $db,
        private readonly string $jwtSecret,
        private readonly RegistrationMailer $registrationMailer
    ) {
    }

    public function handle(): never
    {
        try {
            $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
            $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
            $scriptDirectory = rtrim(
                str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')),
                '/'
            );
            if (
                $scriptDirectory !== '' &&
                ($path === $scriptDirectory || str_starts_with($path, $scriptDirectory . '/'))
            ) {
                $path = substr($path, strlen($scriptDirectory)) ?: '/';
            }
            $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
            $body = $contentType === 'multipart/form-data' ? $_POST : $this->readJsonBody();

            if ($method === 'GET' && $path === '/') {
                $this->respond(200, [
                    'name' => 'Zwiedzak API',
                    'status' => 'ok',
                    'health' => '/health',
                ]);
            }
            if ($method === 'GET' && $path === '/health') {
                $this->db->query('SELECT 1');
                $this->respond(200, ['status' => 'ok']);
            }
            if ($method === 'POST' && $path === '/api/v1/auth/register') {
                $this->register($body);
            }
            if ($method === 'POST' && $path === '/api/v1/auth/register/verify') {
                $this->verifyRegistration($body);
            }
            if ($method === 'POST' && $path === '/api/v1/auth/register/resend') {
                $this->resendRegistrationCode($body);
            }
            if ($method === 'POST' && $path === '/api/v1/auth/login') {
                $this->login($body);
            }
            if ($method === 'POST' && $path === '/api/v1/auth/password-reset') {
                $this->requestPasswordReset($body);
            }
            if ($method === 'POST' && $path === '/api/v1/auth/password-reset/confirm') {
                $this->confirmPasswordReset($body);
            }
            if ($method === 'POST' && $path === '/api/v1/me/password') {
                $this->changePassword($body);
            }
            if ($method === 'GET' && $path === '/api/v1/groups') {
                $this->listGroups();
            }
            if ($method === 'POST' && $path === '/api/v1/groups') {
                $this->createGroup($body);
            }
            if (preg_match('#^/api/v1/groups/([^/]+)/contents$#', $path, $match) === 1 && $method === 'GET') {
                $this->groupContents($match[1]);
            }
            if (preg_match('#^/api/v1/groups/([^/]+)/clear$#', $path, $match) === 1 && $method === 'POST') {
                $this->clearGroup($match[1]);
            }
            if (preg_match('#^/api/v1/groups/([^/]+)$#', $path, $match) === 1 && $method === 'DELETE') {
                $this->deleteGroup($match[1]);
            }
            if (preg_match('#^/api/v1/groups/([^/]+)/members$#', $path, $match) === 1 && $method === 'GET') {
                $this->groupMembers($match[1]);
            }
            if (preg_match('#^/api/v1/groups/([^/]+)/members/([^/]+)$#', $path, $match) === 1 && $method === 'DELETE') {
                $this->removeGroupMember($match[1], $match[2]);
            }
            if (preg_match('#^/api/v1/groups/([^/]+)/invitations$#', $path, $match) === 1 && $method === 'POST') {
                $this->createGroupInvitation($match[1]);
            }
            if ($method === 'POST' && $path === '/api/v1/group-invitations/preview') {
                $this->inspectGroupInvitation($body);
            }
            if ($method === 'POST' && $path === '/api/v1/group-invitations/accept') {
                $this->acceptGroupInvitation($body);
            }
            if (preg_match('#^/api/v1/groups/([^/]+)/members/([^/]+)/message$#', $path, $match) === 1 && $method === 'POST') {
                $this->sendGroupMessage($match[1], $match[2], $body);
            }
            if ($method === 'GET' && $path === '/api/v1/categories') {
                $this->listCategories();
            }
            if ($method === 'GET' && $path === '/api/v1/me') {
                $claims = $this->requireAuth();
                $this->respond(200, ['role' => $this->currentRole($claims)]);
            }
            if ($method === 'POST' && $path === '/api/v1/admin/categories') {
                $this->createCategory($body);
            }
            if (preg_match('#^/api/v1/admin/categories/([^/]+)$#', $path, $match) === 1) {
                if ($method === 'PATCH') {
                    $this->renameCategory(rawurldecode($match[1]), $body);
                }
                if ($method === 'DELETE') {
                    $this->deleteCategory(rawurldecode($match[1]));
                }
            }
            if ($method === 'GET' && $path === '/api/v1/places/search') {
                $this->searchPlaces();
            }
            if ($method === 'GET' && $path === '/api/v1/places/nearby') {
                $this->nearby();
            }
            if ($method === 'GET' && $path === '/api/v1/places/catalog') {
                $this->placesCatalog();
            }
            if ($method === 'POST' && $path === '/api/v1/places') {
                $this->createPlace($body);
            }
            if ($method === 'GET' && $path === '/api/v1/me/places') {
                $this->myPlaces();
            }
            if ($method === 'GET' && $path === '/api/v1/sync/capabilities') {
                $this->syncCapabilities();
            }
            if (preg_match('#^/api/v1/places/([^/]+)/me$#', $path, $match) === 1 && $method === 'PUT') {
                $this->updateUserPlace(rawurldecode($match[1]), $body);
            }
            if (preg_match('#^/api/v1/places/([^/]+)/visits$#', $path, $match) === 1 && $method === 'GET') {
                $this->visitHistory(rawurldecode($match[1]));
            }
            if (preg_match('#^/api/v1/places/([^/]+)/images$#', $path, $match) === 1 && $method === 'POST') {
                $this->addImage(rawurldecode($match[1]), $body, $contentType, $scriptDirectory);
            }
            if (preg_match('#^/api/v1/images/([0-9a-f-]{36})$#', $path, $match) === 1 && $method === 'GET') {
                $this->getUploadedImage($match[1]);
            }
            if (preg_match('#^/api/v1/images/([0-9a-f-]{36})$#', $path, $match) === 1 && $method === 'DELETE') {
                $this->deleteImage($match[1]);
            }
            if (preg_match('#^/api/v1/places/([^/]+)/ratings$#', $path, $match) === 1 && $method === 'POST') {
                $this->ratePlace(rawurldecode($match[1]), $body);
            }
            if (preg_match('#^/api/v1/admin/places/([^/]+)$#', $path, $match) === 1 && $method === 'PATCH') {
                $this->reviewPlace(rawurldecode($match[1]), $body);
            }
            if (preg_match('#^/api/v1/places/([^/]+)$#', $path, $match) === 1 && $method === 'PATCH') {
                $this->editPlace(rawurldecode($match[1]), $body);
            }
            if (preg_match('#^/api/v1/places/([^/]+)$#', $path, $match) === 1 && $method === 'GET') {
                $this->placeDetails(rawurldecode($match[1]));
            }

            $this->respond(404, [
                'message' => 'Route ' . $method . ':' . $path . ' not found',
                'error' => 'Not Found',
                'statusCode' => 404,
            ]);
        } catch (ApiException $error) {
            $this->respond($error->status, $error->payload);
        } catch (Throwable $error) {
            error_log(sprintf(
                'Zwiedzak API error: %s in %s:%d',
                $error->getMessage(),
                $error->getFile(),
                $error->getLine()
            ));
            $this->respond(500, ['error' => 'INTERNAL_SERVER_ERROR']);
        }
    }

    private function listGroups(): never
    {
        $user = $this->requireAuth()['sub'];
        $statement = $this->db->prepare(
            'SELECT g.id, g.name, (g.owner_id = ?) AS isOwner
               FROM travel_groups g JOIN group_members m ON m.group_id = g.id
              WHERE m.user_id = ? ORDER BY g.name, g.id'
        );
        $statement->execute([$user, $user]);
        $groups = $statement->fetchAll();
        foreach ($groups as &$group) {
            $group['isOwner'] = (bool) $group['isOwner'];
        }
        unset($group);
        $this->respond(200, ['items' => $groups]);
    }

    private function createGroup(array $body): never
    {
        $user = $this->requireAuth()['sub'];
        $name = $body['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || $this->characterLength(trim($name)) > 150) {
            $this->invalidRequest(['name' => 'Podaj nazwę grupy o długości do 150 znaków.']);
        }
        $id = $this->uuid();
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
            $lock->execute([$user]);
            if (!$lock->fetch()) {
                throw new ApiException(401, ['error' => 'INVALID_OR_EXPIRED_TOKEN']);
            }
            try {
                $this->db->prepare('INSERT INTO travel_groups (id, owner_id, name) VALUES (?, ?, ?)')
                    ->execute([$id, $user, trim($name)]);
            } catch (PDOException $error) {
                if (($error->errorInfo[1] ?? null) === 1062) {
                    throw new ApiException(409, ['error' => 'GROUP_NAME_TAKEN']);
                }
                throw $error;
            }
            $this->db->prepare('INSERT INTO group_members (group_id, user_id) VALUES (?, ?)')
                ->execute([$id, $user]);
            $migrated = $this->db->prepare('SELECT group_id FROM group_legacy_migrations WHERE user_id = ?');
            $migrated->execute([$user]);
            if (!$migrated->fetch()) {
                $this->db->prepare(
                    'INSERT INTO group_places (group_id, place_id, description, has_description)
                     SELECT ?, old.place_id, pp.description, pp.user_id IS NOT NULL
                       FROM group_legacy_places old
                       LEFT JOIN place_personal_data pp ON pp.user_id = old.user_id AND pp.place_id = old.place_id
                      WHERE old.user_id = ?'
                )->execute([$id, $user]);
                $this->db->prepare(
                    'INSERT IGNORE INTO group_places (group_id, place_id)
                     SELECT ?, i.place_id FROM group_legacy_images old
                       JOIN place_images i ON i.id = old.image_id WHERE old.user_id = ?'
                )->execute([$id, $user]);
                $this->db->prepare(
                    'INSERT INTO group_images (group_id, image_id)
                     SELECT ?, old.image_id FROM group_legacy_images old
                      WHERE old.user_id = ? AND NOT EXISTS
                        (SELECT 1 FROM group_images gi WHERE gi.image_id = old.image_id)'
                )->execute([$id, $user]);
                $this->db->prepare('INSERT INTO group_legacy_migrations (user_id, group_id) VALUES (?, ?)')
                    ->execute([$user, $id]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        $this->respond(201, ['id' => $id, 'name' => trim($name), 'isOwner' => true]);
    }

    private function groupContentCounts(string $groupId, string $owner): array
    {
        $statement = $this->db->prepare(
            'SELECT
                (SELECT COUNT(*) FROM group_members WHERE group_id = ? AND user_id <> ?) AS members,
                (SELECT COUNT(*) FROM group_places WHERE group_id = ?) AS places,
                (SELECT COUNT(*) FROM group_images WHERE group_id = ?) AS images,
                (SELECT COUNT(*) FROM group_invitations
                  WHERE group_id = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()) AS invitations'
        );
        $statement->execute([$groupId, $owner, $groupId, $groupId, $groupId]);
        $counts = array_map('intval', $statement->fetch());
        $counts['hasData'] = array_sum($counts) > 0;
        return $counts;
    }

    private function groupContents(string $groupId): never
    {
        $user = $this->requireAuth()['sub'];
        $this->requireGroupOwner($groupId, $user);
        $this->respond(200, $this->groupContentCounts($groupId, $user));
    }

    private function clearGroup(string $groupId): never
    {
        $this->changeGroup($groupId, false);
    }

    private function deleteGroup(string $groupId): never
    {
        $this->changeGroup($groupId, true);
    }

    private function changeGroup(string $groupId, bool $delete): never
    {
        $user = $this->requireAuth()['sub'];
        $confirm = $_GET['confirmNonEmpty'] ?? 'false';
        if ($delete && !in_array($confirm, ['true', 'false'], true)) {
            $this->invalidRequest(['confirmNonEmpty' => 'Podaj true albo false.']);
        }
        $this->db->beginTransaction();
        try {
            $this->lockGroup($groupId);
            $this->requireGroupOwner($groupId, $user);
            if ($delete && $confirm !== 'true' && $this->groupContentCounts($groupId, $user)['hasData']) {
                throw new ApiException(409, ['error' => 'GROUP_NOT_EMPTY']);
            }
            $filter = $delete ? '' : ' AND (i.added_by <> ? OR NOT EXISTS
                (SELECT 1 FROM user_places up WHERE up.user_id = ? AND up.place_id = i.place_id))';
            $params = $delete ? [$groupId] : [$groupId, $user, $user];
            $images = $this->db->prepare(
                'SELECT i.id, i.added_by, i.image_url FROM place_images i
                 JOIN group_images gi ON gi.image_id = i.id WHERE gi.group_id = ?' . $filter . ' FOR UPDATE'
            );
            $images->execute($params);
            $removedImages = $images->fetchAll();
            $removeImages = $this->db->prepare(
                'DELETE i FROM place_images i JOIN group_images gi ON gi.image_id = i.id
                 WHERE gi.group_id = ?' . $filter
            );
            $removeImages->execute($params);
            if ($delete) {
                $this->db->prepare('DELETE FROM travel_groups WHERE id = ?')->execute([$groupId]);
            } else {
                $this->db->prepare(
                    'DELETE gp FROM group_places gp WHERE gp.group_id = ? AND NOT EXISTS
                      (SELECT 1 FROM user_places up WHERE up.user_id = ? AND up.place_id = gp.place_id)'
                )->execute([$groupId, $user]);
                $this->db->prepare('DELETE FROM group_members WHERE group_id = ? AND user_id <> ?')
                    ->execute([$groupId, $user]);
                $this->db->prepare('DELETE FROM group_invitations WHERE group_id = ?')->execute([$groupId]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        $failed = false;
        foreach ($removedImages as $image) {
            if ($image['image_url'] !== 'local:' . $image['id']) {
                continue;
            }
            $paths = [
                $this->userImageDirectory($image['added_by']) . DIRECTORY_SEPARATOR . $image['id'],
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . $image['id'],
            ];
            foreach ($paths as $path) {
                if (is_file($path) && !unlink($path)) {
                    error_log('Could not remove group image: ' . $path);
                    $failed = true;
                }
            }
        }
        if ($failed) {
            throw new ApiException(500, ['error' => 'GROUP_IMAGE_CLEANUP_FAILED', 'groupDeleted' => $delete]);
        }
        if ($delete) {
            http_response_code(204);
            header('Cache-Control: no-store');
            exit;
        }
        $this->respond(200, ['cleared' => true]);
    }

    private function groupMembers(string $groupId): never
    {
        $user = $this->requireAuth()['sub'];
        $this->requireGroupOwner($groupId, $user);
        $statement = $this->db->prepare(
            'SELECT u.id, u.email, (g.owner_id = u.id) AS isOwner
               FROM group_members m JOIN users u ON u.id = m.user_id
               JOIN travel_groups g ON g.id = m.group_id
              WHERE m.group_id = ? ORDER BY isOwner DESC, u.email'
        );
        $statement->execute([$groupId]);
        $members = $statement->fetchAll();
        foreach ($members as &$member) {
            $member['isOwner'] = (bool) $member['isOwner'];
        }
        unset($member);
        $this->respond(200, ['items' => $members]);
    }

    private function removeGroupMember(string $groupId, string $memberId): never
    {
        $user = $this->requireAuth()['sub'];
        $this->requireGroupOwner($groupId, $user);
        if ($memberId === $user) {
            $this->invalidRequest(['member' => 'Nie można usunąć właściciela grupy.']);
        }
        $statement = $this->db->prepare('DELETE FROM group_members WHERE group_id = ? AND user_id = ?');
        $statement->execute([$groupId, $memberId]);
        if ($statement->rowCount() === 0) {
            throw new ApiException(404, ['error' => 'GROUP_MEMBER_NOT_FOUND']);
        }
        $this->respond(200, ['removed' => true]);
    }

    private function createGroupInvitation(string $groupId): never
    {
        $user = $this->requireAuth()['sub'];
        $this->requireGroupOwner($groupId, $user);
        $token = bin2hex(random_bytes(32));
        $this->db->prepare(
            'INSERT INTO group_invitations (token_hash, group_id, expires_at)
             VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY))'
        )->execute([hash('sha256', $token), $groupId]);
        $this->respond(201, ['link' => 'zwiedzak://invite/' . $token, 'expiresInSeconds' => 604800]);
    }

    private function invitationToken(array $body): string
    {
        $token = $body['token'] ?? null;
        if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            $this->invalidRequest(['token' => 'Niepoprawne zaproszenie.']);
        }
        return $token;
    }

    private function inspectGroupInvitation(array $body): never
    {
        $this->requireAuth();
        $token = $this->invitationToken($body);
        $statement = $this->db->prepare(
            'SELECT g.id, g.name FROM group_invitations i
               JOIN travel_groups g ON g.id = i.group_id
              WHERE i.token_hash = ? AND i.used_at IS NULL AND i.expires_at > UTC_TIMESTAMP()'
        );
        $statement->execute([hash('sha256', $token)]);
        $group = $statement->fetch();
        if (!$group) {
            throw new ApiException(404, ['error' => 'INVITATION_NOT_FOUND']);
        }
        $this->respond(200, $group);
    }

    private function acceptGroupInvitation(array $body): never
    {
        $user = $this->requireAuth()['sub'];
        $token = $this->invitationToken($body);
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT group_id FROM group_invitations
                  WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() FOR UPDATE'
            );
            $hash = hash('sha256', $token);
            $statement->execute([$hash]);
            $invitation = $statement->fetch();
            if (!$invitation) {
                throw new ApiException(404, ['error' => 'INVITATION_NOT_FOUND']);
            }
            $this->db->prepare('INSERT INTO group_members (group_id, user_id) VALUES (?, ?)
                ON DUPLICATE KEY UPDATE user_id = user_id')->execute([$invitation['group_id'], $user]);
            $this->db->prepare('UPDATE group_invitations SET used_at = UTC_TIMESTAMP() WHERE token_hash = ?')
                ->execute([$hash]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        $this->respond(200, ['groupId' => $invitation['group_id']]);
    }

    private function sendGroupMessage(string $groupId, string $memberId, array $body): never
    {
        $user = $this->requireAuth()['sub'];
        $group = $this->requireGroupOwner($groupId, $user);
        $message = $body['message'] ?? null;
        if (!is_string($message) || trim($message) === '' || $this->characterLength($message) > 1000) {
            $this->invalidRequest(['message' => 'Wiadomość musi mieć od 1 do 1000 znaków.']);
        }
        $statement = $this->db->prepare(
            'SELECT u.email FROM group_members m JOIN users u ON u.id = m.user_id
              WHERE m.group_id = ? AND m.user_id = ?'
        );
        $statement->execute([$groupId, $memberId]);
        $member = $statement->fetch();
        if (!$member) {
            throw new ApiException(404, ['error' => 'GROUP_MEMBER_NOT_FOUND']);
        }
        try {
            $this->registrationMailer->sendGroupMessage($member['email'], $group['name'], trim($message));
        } catch (EmailDeliveryException $error) {
            error_log('Group message delivery failed: ' . $error->getMessage());
            throw new ApiException(503, ['error' => 'EMAIL_DELIVERY_FAILED']);
        }
        $this->respond(200, ['sent' => true]);
    }

    private function requireGroup(string $groupId, string $user): array
    {
        $statement = $this->db->prepare(
            'SELECT g.id, g.name, g.owner_id FROM travel_groups g
               JOIN group_members m ON m.group_id = g.id
              WHERE g.id = ? AND m.user_id = ?'
        );
        $statement->execute([$groupId, $user]);
        $group = $statement->fetch();
        if (!$group) {
            throw new ApiException(403, ['error' => 'GROUP_ACCESS_DENIED']);
        }
        return $group;
    }

    private function requireGroupOwner(string $groupId, string $user): array
    {
        $group = $this->requireGroup($groupId, $user);
        if ($group['owner_id'] !== $user) {
            throw new ApiException(403, ['error' => 'GROUP_OWNER_REQUIRED']);
        }
        return $group;
    }

    private function lockGroup(string $groupId): void
    {
        $statement = $this->db->prepare('SELECT id FROM travel_groups WHERE id = ? FOR UPDATE');
        $statement->execute([$groupId]);
    }

    private function activeGroup(?array $claims, bool $required = false): ?string
    {
        $groupId = $_SERVER['HTTP_X_GROUP_ID'] ?? '';
        if ($groupId === '') {
            if ($required) {
                throw new ApiException(400, ['error' => 'GROUP_REQUIRED']);
            }
            return null;
        }
        if ($claims === null) {
            throw new ApiException(401, ['error' => 'UNAUTHORIZED']);
        }
        $this->requireGroup($groupId, $claims['sub']);
        return $groupId;
    }

    private function register(array $body): never
    {
        $email = $body['email'] ?? null;
        $password = $body['password'] ?? null;
        if (is_string($email)) {
            $email = strtolower(trim($email));
        }
        if (
            !is_string($email) ||
            strlen($email) > 254 ||
            filter_var($email, FILTER_VALIDATE_EMAIL) === false ||
            !is_string($password) ||
            $this->characterLength($password) < 10 ||
            $this->characterLength($password) > 128
        ) {
            $this->invalidRequest(['email/password' => 'Podaj poprawny e-mail i hasło (10–128 znaków).']);
        }

        $this->purgeOldPendingRegistrations();
        $statement = $this->db->prepare('SELECT 1 FROM users WHERE email = ? LIMIT 1');
        $statement->execute([$email]);
        if ($statement->fetchColumn() === false) {
            $this->createRegistrationCode($email, password_hash($password, PASSWORD_DEFAULT));
        }

        $this->respondRegistrationStarted();
    }

    private function verifyRegistration(array $body): never
    {
        $email = $body['email'] ?? null;
        $code = $body['code'] ?? null;
        if (is_string($email)) {
            $email = strtolower(trim($email));
        }
        if (
            !is_string($email) ||
            strlen($email) > 254 ||
            filter_var($email, FILTER_VALIDATE_EMAIL) === false ||
            !is_string($code) ||
            preg_match('/^\d{6}$/D', $code) !== 1
        ) {
            $this->invalidRequest(['email/code' => 'Podaj poprawny e-mail i 6-cyfrowy kod.']);
        }

        $this->purgeOldPendingRegistrations();
        $invalidCode = false;
        $tooManyAttempts = false;
        $alreadyRegistered = false;
        $userId = null;
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT password_hash, code_hash, failed_attempts,
                        (expires_at <= UTC_TIMESTAMP()) AS is_expired
                 FROM pending_registrations
                 WHERE email = ?
                 FOR UPDATE'
            );
            $statement->execute([$email]);
            $registration = $statement->fetch();

            if (!$registration) {
                $invalidCode = true;
            } elseif ((int) $registration['is_expired'] === 1) {
                $delete = $this->db->prepare('DELETE FROM pending_registrations WHERE email = ?');
                $delete->execute([$email]);
                $invalidCode = true;
            } elseif ((int) $registration['failed_attempts'] >= 5) {
                $tooManyAttempts = true;
            } elseif (!RegistrationCodes::matches(
                $email,
                $code,
                $registration['code_hash'],
                $this->jwtSecret
            )) {
                $attempts = (int) $registration['failed_attempts'] + 1;
                $update = $this->db->prepare(
                    'UPDATE pending_registrations SET failed_attempts = ? WHERE email = ?'
                );
                $update->execute([$attempts, $email]);
                $tooManyAttempts = $attempts >= 5;
                $invalidCode = !$tooManyAttempts;
            } else {
                $existingUser = $this->db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1 FOR UPDATE');
                $existingUser->execute([$email]);
                if ($existingUser->fetch()) {
                    $delete = $this->db->prepare('DELETE FROM pending_registrations WHERE email = ?');
                    $delete->execute([$email]);
                    $alreadyRegistered = true;
                } else {
                    $userId = $this->uuid();
                    $insert = $this->db->prepare(
                        'INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)'
                    );
                    $insert->execute([$userId, $email, $registration['password_hash']]);
                    $delete = $this->db->prepare('DELETE FROM pending_registrations WHERE email = ?');
                    $delete->execute([$email]);
                }
            }
            $this->db->commit();
        } catch (PDOException $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($error->getCode() === '23000') {
                throw new ApiException(409, ['error' => 'EMAIL_ALREADY_REGISTERED']);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        if ($tooManyAttempts) {
            throw new ApiException(429, ['error' => 'TOO_MANY_CODE_ATTEMPTS']);
        }
        if ($invalidCode) {
            throw new ApiException(400, ['error' => 'INVALID_OR_EXPIRED_CODE']);
        }
        if ($alreadyRegistered) {
            throw new ApiException(409, ['error' => 'EMAIL_ALREADY_REGISTERED']);
        }
        if ($userId === null) {
            throw new RuntimeException('Verified registration did not create a user.');
        }

        $this->respond(201, [
            'accessToken' => Jwt::issue($userId, 'user', $this->jwtSecret),
            'tokenType' => 'Bearer',
            'expiresIn' => 7200,
        ]);
    }

    private function resendRegistrationCode(array $body): never
    {
        $email = $body['email'] ?? null;
        if (is_string($email)) {
            $email = strtolower(trim($email));
        }
        if (
            !is_string($email) ||
            strlen($email) > 254 ||
            filter_var($email, FILTER_VALIDATE_EMAIL) === false
        ) {
            $this->invalidRequest(['email' => 'Podaj poprawny adres e-mail.']);
        }

        $this->purgeOldPendingRegistrations();
        $userStatement = $this->db->prepare('SELECT 1 FROM users WHERE email = ? LIMIT 1');
        $userStatement->execute([$email]);
        if ($userStatement->fetchColumn() === false) {
            $this->resendPendingRegistrationCode($email);
        }

        $this->respondRegistrationStarted();
    }

    private function createRegistrationCode(string $email, string $passwordHash): void
    {
        $code = RegistrationCodes::generate();
        $codeHash = RegistrationCodes::hash($email, $code, $this->jwtSecret);
        $this->db->beginTransaction();
        try {
            $insert = $this->db->prepare(
                'INSERT INTO pending_registrations
                    (email, password_hash, code_hash, expires_at, failed_attempts,
                     last_sent_at, send_window_started_at, sends_in_window)
                 VALUES (?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), 0,
                         UTC_TIMESTAMP(), UTC_TIMESTAMP(), 1)
                 ON DUPLICATE KEY UPDATE email = VALUES(email)'
            );
            $insert->execute([$email, $passwordHash, $codeHash]);
            $isNewRegistration = $insert->rowCount() === 1;

            $select = $this->db->prepare(
                'SELECT code_hash, sends_in_window,
                        TIMESTAMPDIFF(SECOND, last_sent_at, UTC_TIMESTAMP()) AS seconds_since_sent,
                        TIMESTAMPDIFF(SECOND, send_window_started_at, UTC_TIMESTAMP()) AS seconds_since_window
                 FROM pending_registrations
                 WHERE email = ?
                 FOR UPDATE'
            );
            $select->execute([$email]);
            $pending = $select->fetch();
            if (!$pending) {
                throw new RuntimeException('Pending registration was not created.');
            }

            if (!$isNewRegistration && !$this->canSendRegistrationCode($pending)) {
                $this->db->commit();
                return;
            }
            if (!$isNewRegistration) {
                $this->updatePendingRegistrationCode($email, $passwordHash, $codeHash);
            }
            $this->db->commit();
        } catch (PDOException $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($error->getCode() === '23000') {
                return;
            }
            throw $error;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        $this->deliverRegistrationCode($email, $code, $codeHash);
    }

    private function resendPendingRegistrationCode(string $email): void
    {
        $code = RegistrationCodes::generate();
        $codeHash = RegistrationCodes::hash($email, $code, $this->jwtSecret);
        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare(
                'SELECT password_hash, sends_in_window,
                        TIMESTAMPDIFF(SECOND, last_sent_at, UTC_TIMESTAMP()) AS seconds_since_sent,
                        TIMESTAMPDIFF(SECOND, send_window_started_at, UTC_TIMESTAMP()) AS seconds_since_window
                 FROM pending_registrations
                 WHERE email = ?
                 FOR UPDATE'
            );
            $select->execute([$email]);
            $pending = $select->fetch();
            if (!$pending || !$this->canSendRegistrationCode($pending)) {
                $this->db->commit();
                return;
            }
            $this->updatePendingRegistrationCode($email, null, $codeHash);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        $this->deliverRegistrationCode($email, $code, $codeHash);
    }

    private function updatePendingRegistrationCode(
        string $email,
        ?string $passwordHash,
        string $codeHash
    ): void {
        $update = $this->db->prepare(
            'UPDATE pending_registrations
             SET password_hash = COALESCE(?, password_hash),
                 code_hash = ?,
                 expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE),
                 failed_attempts = 0,
                 sends_in_window = CASE
                     WHEN TIMESTAMPDIFF(SECOND, send_window_started_at, UTC_TIMESTAMP()) >= 3600 THEN 1
                     ELSE sends_in_window + 1
                 END,
                 send_window_started_at = CASE
                     WHEN TIMESTAMPDIFF(SECOND, send_window_started_at, UTC_TIMESTAMP()) >= 3600 THEN UTC_TIMESTAMP()
                     ELSE send_window_started_at
                 END,
                 last_sent_at = UTC_TIMESTAMP()
             WHERE email = ?'
        );
        $update->execute([$passwordHash, $codeHash, $email]);
    }

    private function canSendRegistrationCode(array $pending): bool
    {
        return (int) $pending['seconds_since_sent'] >= 60
            && (
                (int) $pending['seconds_since_window'] >= 3600
                || (int) $pending['sends_in_window'] < 5
            );
    }

    private function purgeOldPendingRegistrations(): void
    {
        $this->db->exec(
            'DELETE FROM pending_registrations
             WHERE expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)'
        );
    }

    private function deliverRegistrationCode(string $email, string $code, string $codeHash): void
    {
        try {
            $this->registrationMailer->sendVerificationCode($email, $code);
        } catch (EmailDeliveryException $error) {
            error_log('Zwiedzak registration email delivery failed: ' . $error->getMessage());
            $delete = $this->db->prepare(
                'DELETE FROM pending_registrations WHERE email = ? AND code_hash = ?'
            );
            $delete->execute([$email, $codeHash]);
            throw new ApiException(503, ['error' => 'EMAIL_DELIVERY_FAILED']);
        }
    }

    private function respondRegistrationStarted(): never
    {
        $this->respond(202, [
            'status' => 'verification_required',
            'expiresIn' => 600,
            'resendAfter' => 60,
        ]);
    }

    private function login(array $body): never
    {
        $email = $body['email'] ?? null;
        $password = $body['password'] ?? null;
        if (
            !is_string($email) ||
            strlen($email) > 254 ||
            filter_var($email, FILTER_VALIDATE_EMAIL) === false ||
            !is_string($password) ||
            $password === '' ||
            $this->characterLength($password) > 128
        ) {
            $this->invalidRequest(['email/password' => 'Podaj poprawny e-mail i hasło.']);
        }

        $statement = $this->db->prepare(
            'SELECT id, password_hash, role, auth_version FROM users WHERE email = ? LIMIT 1'
        );
        $statement->execute([strtolower(trim($email))]);
        $user = $statement->fetch();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            throw new ApiException(401, ['error' => 'INVALID_CREDENTIALS']);
        }

        $this->respond(200, [
            'accessToken' => Jwt::issue($user['id'], $user['role'], $this->jwtSecret, (int) $user['auth_version']),
            'tokenType' => 'Bearer',
            'expiresIn' => 7200,
        ]);
    }

    private function requestPasswordReset(array $body): never
    {
        $email = $body['email'] ?? null;
        if (!is_string($email) || strlen(trim($email)) > 254 || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
            $this->invalidRequest(['email' => 'Podaj poprawny adres e-mail.']);
        }
        $email = strtolower(trim($email));
        $code = RegistrationCodes::generate();
        $hash = RegistrationCodes::hash('password-reset:' . $email, $code, $this->jwtSecret);
        $send = false;
        $userId = null;
        $this->db->beginTransaction();
        try {
            $user = $this->db->prepare('SELECT id FROM users WHERE email = ? FOR UPDATE');
            $user->execute([$email]);
            $userId = $user->fetchColumn();
            if ($userId !== false) {
                $select = $this->db->prepare(
                    'SELECT sends_in_window,
                            TIMESTAMPDIFF(SECOND, last_sent_at, UTC_TIMESTAMP()) AS seconds_since_sent,
                            TIMESTAMPDIFF(SECOND, send_window_started_at, UTC_TIMESTAMP()) AS seconds_since_window
                       FROM password_resets WHERE user_id = ? FOR UPDATE'
                );
                $select->execute([$userId]);
                $pending = $select->fetch();
                if (!$pending) {
                    $this->db->prepare(
                        'INSERT INTO password_resets
                            (user_id, code_hash, expires_at, last_sent_at, send_window_started_at)
                         VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), UTC_TIMESTAMP(), UTC_TIMESTAMP())'
                    )->execute([$userId, $hash]);
                    $send = true;
                } elseif ($this->canSendRegistrationCode($pending)) {
                    $this->db->prepare(
                        'UPDATE password_resets SET code_hash = ?, expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE),
                            failed_attempts = 0,
                            sends_in_window = CASE WHEN TIMESTAMPDIFF(SECOND, send_window_started_at, UTC_TIMESTAMP()) >= 3600
                                THEN 1 ELSE sends_in_window + 1 END,
                            send_window_started_at = CASE WHEN TIMESTAMPDIFF(SECOND, send_window_started_at, UTC_TIMESTAMP()) >= 3600
                                THEN UTC_TIMESTAMP() ELSE send_window_started_at END,
                            last_sent_at = UTC_TIMESTAMP() WHERE user_id = ?'
                    )->execute([$hash, $userId]);
                    $send = true;
                }
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        if ($send) {
            try {
                $this->registrationMailer->sendPasswordResetCode($email, $code);
            } catch (EmailDeliveryException $error) {
                error_log('Zwiedzak password reset email delivery failed: ' . $error->getMessage());
                $this->db->prepare('UPDATE password_resets SET code_hash = NULL WHERE user_id = ? AND code_hash = ?')
                    ->execute([$userId, $hash]);
            }
        }
        $this->respond(202, ['status' => 'reset_requested', 'expiresIn' => 600, 'resendAfter' => 60]);
    }

    private function confirmPasswordReset(array $body): never
    {
        $email = $body['email'] ?? null;
        $code = $body['code'] ?? null;
        $password = $body['newPassword'] ?? null;
        if (!is_string($email) || strlen(trim($email)) > 254 || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)
            || !is_string($code) || preg_match('/^\d{6}$/D', $code) !== 1
            || !is_string($password) || $this->characterLength($password) < 10 || $this->characterLength($password) > 128) {
            $this->invalidRequest(['email/code/newPassword' => 'Podaj poprawny e-mail, kod i hasło (10–128 znaków).']);
        }
        $email = strtolower(trim($email));
        $success = false;
        $this->db->beginTransaction();
        try {
            $user = $this->db->prepare('SELECT id FROM users WHERE email = ? FOR UPDATE');
            $user->execute([$email]);
            $userId = $user->fetchColumn();
            if ($userId !== false) {
                $select = $this->db->prepare(
                    'SELECT code_hash, failed_attempts, (expires_at <= UTC_TIMESTAMP()) AS expired
                       FROM password_resets WHERE user_id = ? FOR UPDATE'
                );
                $select->execute([$userId]);
                $pending = $select->fetch();
                if ($pending && $pending['code_hash'] !== null && !(int) $pending['expired']
                    && (int) $pending['failed_attempts'] < 5) {
                    if (RegistrationCodes::matches('password-reset:' . $email, $code, $pending['code_hash'], $this->jwtSecret)) {
                        $this->db->prepare('UPDATE users SET password_hash = ?, auth_version = auth_version + 1 WHERE id = ?')
                            ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
                        $this->db->prepare('UPDATE password_resets SET code_hash = NULL WHERE user_id = ?')
                            ->execute([$userId]);
                        $success = true;
                    } else {
                        $this->db->prepare('UPDATE password_resets SET failed_attempts = failed_attempts + 1 WHERE user_id = ?')
                            ->execute([$userId]);
                    }
                }
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        if (!$success) {
            throw new ApiException(400, ['error' => 'INVALID_OR_EXPIRED_CODE']);
        }
        $this->respond(200, ['status' => 'password_changed']);
    }

    private function changePassword(array $body): never
    {
        $claims = $this->requireAuth();
        $current = $body['currentPassword'] ?? null;
        $password = $body['newPassword'] ?? null;
        if (!is_string($current) || $current === '' || $this->characterLength($current) > 128
            || !is_string($password) || $this->characterLength($password) < 10 || $this->characterLength($password) > 128) {
            $this->invalidRequest(['password' => 'Podaj obecne hasło i nowe hasło (10–128 znaków).']);
        }
        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare('SELECT password_hash, auth_version FROM users WHERE id = ? FOR UPDATE');
            $select->execute([$claims['sub']]);
            $user = $select->fetch();
            if (!$user || (int) $user['auth_version'] !== ($claims['authVersion'] ?? 0)
                || !password_verify($current, $user['password_hash'])) {
                throw new ApiException(400, ['error' => 'INVALID_CURRENT_PASSWORD']);
            }
            $this->db->prepare('UPDATE users SET password_hash = ?, auth_version = auth_version + 1 WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $claims['sub']]);
            $this->db->prepare('UPDATE password_resets SET code_hash = NULL WHERE user_id = ?')->execute([$claims['sub']]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        $this->respond(200, ['status' => 'password_changed']);
    }

    private function placesCatalog(): never
    {
        $claims = $this->optionalAuth();
        $groupId = $this->activeGroup($claims);
        $groupSql = $groupId === null ? 'NULL' : $this->db->quote($groupId);
        $userSql = $claims === null ? 'NULL' : $this->db->quote($claims['sub']);
        $limit = $this->queryInt('limit', 1, 5000, 1000);
        $cursor = $_GET['cursor'] ?? null;
        if ($cursor !== null && (!is_string($cursor) || !preg_match('/^[0-9a-f-]{36}$/i', $cursor))) {
            $this->invalidRequest(['cursor' => 'Nieprawidłowy kursor strony katalogu.']);
        }

        $conditions = ["p.visibility = 'public'", "p.status = 'approved'", 'p.id > ?'];
        $parameters = [$claims['sub'] ?? '', $cursor ?? ''];
        if (isset($_GET['since'])) {
            $since = trim((string) $_GET['since']);
            $parsedSince = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $since);
            if ($parsedSince === false) {
                $this->invalidRequest(['since' => 'Podaj datę ISO 8601, np. 2026-12-22T08:27:49Z.']);
            }
            $conditions[] = 'p.updated_at >= ?';
            $parameters[] = $parsedSince->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }

        $parameters[] = $limit + 1;
        $sql = 'SELECT p.id, p.updated_at AS updatedAt, ' . self::PERSONAL_FIELDS_SQL . ',
                       p.source_name AS sourceName, p.source_url AS sourceUrl,
                       p.source_license AS sourceLicense,
                       p.location_precision AS locationPrecision,
                       up.status AS visitStatus,
                       ' . self::LAST_VISITED_SQL . ' AS lastVisitedAt,
                       ' . self::VISIT_COUNT_SQL . ' AS visitCount,
                       (SELECT score FROM place_ratings own_rating
                         WHERE own_rating.user_id = ' . $userSql . ' AND own_rating.place_id = p.id) AS myRating,
                       ' . self::PERSONAL_IMAGE_SQL . ' AS thumbnailUrl,
                       COALESCE(AVG(r.score), 0) AS averageRating,
                       COUNT(r.user_id) AS ratingsCount
                  FROM places p
                  LEFT JOIN user_places up ON up.place_id = p.id AND up.user_id = ?
                  LEFT JOIN group_places gp ON gp.place_id = p.id AND gp.group_id = ' . $groupSql . '
                  LEFT JOIN place_ratings r ON r.place_id = p.id
                 WHERE ' . implode(' AND ', $conditions) . '
                 GROUP BY p.id, up.status, up.user_id, gp.group_id, gp.place_id
                 ORDER BY p.id ASC
                 LIMIT ?';

        $statement = $this->db->prepare($sql);
        $this->execute($statement, $parameters);
        $rows = $statement->fetchAll();
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        foreach ($rows as &$item) {
            $item['latitude'] = (float) $item['latitude'];
            $item['longitude'] = (float) $item['longitude'];
            $item['hasAccommodation'] = (bool) $item['hasAccommodation'];
            $item['hasFood'] = (bool) $item['hasFood'];
            $item['averageRating'] = (float) $item['averageRating'];
            $item['ratingsCount'] = (int) $item['ratingsCount'];
            $item['visitCount'] = $claims === null ? null : (int) $item['visitCount'];
            $item['myRating'] = $item['myRating'] === null ? null : (int) $item['myRating'];
            $item['isVisited'] = in_array($item['visitStatus'], ['visited', 'avoid'], true);
            $item['markerColor'] = $this->markerColor($item['visitStatus']);
            $item['thumbnailUrl'] = $this->imageUrl($item['thumbnailUrl']);
        }
        unset($item);

        $nextCursor = $hasMore && $rows !== [] ? $rows[count($rows) - 1]['id'] : null;
        $totalStatement = $this->db->query(
            "SELECT COUNT(*) AS total FROM places
             WHERE visibility = 'public' AND status = 'approved'"
        );
        $total = (int) ($totalStatement->fetch()['total'] ?? 0);
        $this->respond(200, [
            'items' => $rows,
            'count' => count($rows),
            'total' => $total,
            'nextCursor' => $nextCursor,
            'complete' => !$hasMore,
            'serverTime' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    private function nearby(): never
    {
        $claims = $this->optionalAuth();
        $groupId = $this->activeGroup($claims);
        $groupSql = $groupId === null ? 'NULL' : $this->db->quote($groupId);
        $latitude = $this->queryFloat('lat', -90, 90);
        $longitude = $this->queryFloat('lng', -180, 180);
        $radius = $this->queryInt('radiusMeters', 100, 300_000, 10_000);
        $limit = $this->queryInt('limit', 1, 100, 50);
        $latitudeDelta = $radius / 111_320;
        $longitudeDelta = $radius / (111_320 * max(abs(cos(deg2rad($latitude))), 0.01));

        $mine = $this->mineFilter($claims);
        $conditions = [
            $mine['visibility'],
            'p.latitude BETWEEN ? AND ?',
            'p.longitude BETWEEN ? AND ?',
        ];
        $parameters = [
            $longitude,
            $latitude,
        ];
        if ($claims !== null) {
            $parameters[] = $claims['sub'];
        }
        array_push($parameters,
            $latitude - $latitudeDelta,
            $latitude + $latitudeDelta,
            $longitude - $longitudeDelta,
            $longitude + $longitudeDelta,
        );
        if ($mine['membership'] !== null) {
            $conditions[] = $mine['membership'];
        }
        foreach (['food' => 'has_food', 'accommodation' => 'has_accommodation'] as $filter => $column) {
            if (isset($_GET[$filter])) {
                if (!in_array($_GET[$filter], ['true', 'false'], true)) {
                    $this->invalidRequest([$filter => 'Dozwolone wartości to true lub false.']);
                }
                $conditions[] = 'p.' . $column . ' = ?';
                $parameters[] = $_GET[$filter] === 'true' ? 1 : 0;
            }
        }
        $parameters[] = $radius;
        $parameters[] = $limit;
        $userPlacesJoin = $claims === null
            ? 'LEFT JOIN user_places up ON up.place_id = p.id AND 1 = 0'
            : 'LEFT JOIN user_places up ON up.place_id = p.id AND up.user_id = ?';

        $sql = 'SELECT p.id, ' . self::PERSONAL_FIELDS_SQL . ',
                       p.source_name AS sourceName, p.source_url AS sourceUrl,
                       p.source_license AS sourceLicense,
                       p.location_precision AS locationPrecision,
                       ROUND(ST_Distance_Sphere(POINT(p.longitude, p.latitude), POINT(?, ?))) AS distanceMeters,
                       ANY_VALUE(up.status) AS visitStatus,
                       ' . self::LAST_VISITED_SQL . ' AS lastVisitedAt,
                       ' . self::PERSONAL_IMAGE_SQL . ' AS thumbnailUrl,
                       COALESCE(AVG(r.score), 0) AS averageRating,
                       COUNT(r.user_id) AS ratingsCount
                  FROM places p
                  LEFT JOIN place_ratings r ON r.place_id = p.id
                  ' . $userPlacesJoin . '
                  LEFT JOIN group_places gp ON gp.place_id = p.id AND gp.group_id = ' . $groupSql . '
                 WHERE ' . implode(' AND ', $conditions) . '
                 GROUP BY p.id, up.status, up.user_id, gp.group_id, gp.place_id
                HAVING distanceMeters <= ?
                 ORDER BY distanceMeters ASC
                 LIMIT ?';
        $statement = $this->db->prepare($sql);
        $this->execute($statement, $parameters);
        $items = $statement->fetchAll();
        foreach ($items as &$item) {
            $item['latitude'] = (float) $item['latitude'];
            $item['longitude'] = (float) $item['longitude'];
            $item['hasAccommodation'] = (bool) $item['hasAccommodation'];
            $item['hasFood'] = (bool) $item['hasFood'];
            $item['distanceMeters'] = (int) $item['distanceMeters'];
            $item['averageRating'] = (float) $item['averageRating'];
            $item['ratingsCount'] = (int) $item['ratingsCount'];
            $item['markerColor'] = $this->markerColor($item['visitStatus']);
            $item['thumbnailUrl'] = $this->imageUrl($item['thumbnailUrl']);
        }
        unset($item);

        $this->respond(200, ['items' => $items, 'count' => count($items)]);
    }

    private function mineFilter(?array $claims): array
    {
        $mine = $_GET['mine'] ?? null;
        if ($mine !== null && !in_array($mine, ['true', 'false'], true)) {
            $this->invalidRequest(['mine' => 'Dozwolone wartości to true lub false.']);
        }
        $public = "(p.visibility = 'public' AND p.status = 'approved')";
        if ($mine !== 'true') {
            return ['visibility' => $public, 'membership' => null];
        }
        if ($claims === null) {
            throw new ApiException(401, ['error' => 'UNAUTHORIZED']);
        }
        $owner = $this->db->quote($claims['sub']);
        return [
            'visibility' => "($public OR p.owner_id = $owner)",
            'membership' => "(up.user_id IS NOT NULL OR gp.group_id IS NOT NULL)",
        ];
    }

    private function searchPlaces(): never
    {
        $name = $this->querySearchText('name', 150);
        $address = $this->querySearchText('address', 255);
        $visited = $_GET['visited'] ?? null;
        if ($visited !== null && !in_array($visited, ['true', 'false'], true)) {
            $this->invalidRequest(['visited' => 'Dozwolone wartości to true lub false.']);
        }
        if ($name === null && $address === null && $visited === null && ($_GET['mine'] ?? null) !== 'true') {
            $this->invalidRequest(['search' => 'Podaj name, address, visited lub mine=true.']);
        }

        $claims = $this->optionalAuth();
        $groupId = $this->activeGroup($claims);
        $groupSql = $groupId === null ? 'NULL' : $this->db->quote($groupId);
        if ($visited !== null && $claims === null) {
            throw new ApiException(401, ['error' => 'UNAUTHORIZED']);
        }

        $mine = $this->mineFilter($claims);
        $conditions = [$mine['visibility']];
        if ($mine['membership'] !== null) {
            $conditions[] = $mine['membership'];
        }
        $parameters = [$claims['sub'] ?? null];
        if ($name !== null) {
            $conditions[] = "p.name LIKE ? ESCAPE '!'";
            $parameters[] = '%' . $this->escapeLikePattern($name) . '%';
        }
        if ($address !== null) {
            $conditions[] = "p.address LIKE ? ESCAPE '!'";
            $parameters[] = '%' . $this->escapeLikePattern($address) . '%';
        }
        if ($visited === 'true') {
            $conditions[] = "up.status IN ('visited', 'avoid')";
        } elseif ($visited === 'false') {
            $conditions[] = "(up.status IS NULL OR up.status = 'planned')";
        }

        $limit = $this->queryInt('limit', 1, 100, 50);
        $parameters[] = $limit;
        $statement = $this->db->prepare(
            'SELECT p.id, ' . self::PERSONAL_FIELDS_SQL . ',
                    p.source_name AS sourceName, p.source_url AS sourceUrl,
                    p.source_license AS sourceLicense,
                    p.location_precision AS locationPrecision,
                    up.status AS visitStatus,
                    ' . self::LAST_VISITED_SQL . ' AS lastVisitedAt,
                    ' . self::PERSONAL_IMAGE_SQL . ' AS thumbnailUrl,
                    COALESCE(AVG(r.score), 0) AS averageRating,
                    COUNT(r.user_id) AS ratingsCount
               FROM places p
               LEFT JOIN user_places up ON up.place_id = p.id AND up.user_id = ?
               LEFT JOIN group_places gp ON gp.place_id = p.id AND gp.group_id = ' . $groupSql . '
               LEFT JOIN place_ratings r ON r.place_id = p.id
              WHERE ' . implode(' AND ', $conditions) . '
              GROUP BY p.id, up.status, up.user_id, gp.group_id, gp.place_id
              ORDER BY name ASC
              LIMIT ?'
        );
        $this->execute($statement, $parameters);
        $items = $statement->fetchAll();
        foreach ($items as &$item) {
            $item['latitude'] = (float) $item['latitude'];
            $item['longitude'] = (float) $item['longitude'];
            $item['hasAccommodation'] = (bool) $item['hasAccommodation'];
            $item['hasFood'] = (bool) $item['hasFood'];
            $item['averageRating'] = (float) $item['averageRating'];
            $item['ratingsCount'] = (int) $item['ratingsCount'];
            $item['isVisited'] = in_array($item['visitStatus'], ['visited', 'avoid'], true);
            $item['markerColor'] = $this->markerColor($item['visitStatus']);
            $item['thumbnailUrl'] = $this->imageUrl($item['thumbnailUrl']);
        }
        unset($item);

        $this->respond(200, ['items' => $items, 'count' => count($items)]);
    }

    private function placeDetails(string $placeId): never
    {
        $statement = $this->db->prepare(
            'SELECT p.id, p.owner_id, p.name, p.description, p.address, p.category,
                    p.source_name AS sourceName, p.source_url AS sourceUrl,
                    p.source_license AS sourceLicense,
                    p.location_precision AS locationPrecision,
                    p.latitude, p.longitude, p.has_accommodation AS hasAccommodation,
                    p.has_food AS hasFood, p.visibility, p.status,
                    COALESCE(AVG(r.score), 0) AS averageRating,
                    COUNT(r.user_id) AS ratingsCount
               FROM places p
               LEFT JOIN place_ratings r ON r.place_id = p.id
              WHERE p.id = ?
              GROUP BY p.id'
        );
        $statement->execute([$placeId]);
        $place = $statement->fetch();
        if (!$place) {
            throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
        }

        $claims = $this->optionalAuth();
        $groupId = $this->activeGroup($claims);
        $isOwner = ($claims['sub'] ?? null) === $place['owner_id'];
        if (!(($place['visibility'] === 'public' && $place['status'] === 'approved') || $isOwner)) {
            throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
        }

        $imagesStatement = $this->db->prepare(
            'SELECT i.id, i.added_by, i.image_url AS imageUrl, i.caption, i.created_at AS createdAt
               FROM place_images i JOIN group_images gi ON gi.image_id = i.id
              WHERE i.place_id = ? AND gi.group_id = ? ORDER BY i.created_at, i.id'
        );
        $imagesStatement->execute([$placeId, $groupId]);
        $visitStatus = null;
        $lastVisitedAt = null;
        $visitCount = $claims === null ? null : 0;
        $myRating = null;
        if ($claims !== null) {
            $visitStatement = $this->db->prepare(
                "SELECT up.status,
                        DATE_FORMAT((SELECT MAX(v.visited_at) FROM place_visits v
                            WHERE v.user_id = up.user_id AND v.place_id = up.place_id),
                            '%Y-%m-%dT%H:%i:%s.%fZ') AS lastVisitedAt,
                        (SELECT COUNT(*) FROM place_visits v
                            WHERE v.user_id = up.user_id AND v.place_id = up.place_id) AS visitCount
                   FROM user_places up WHERE up.user_id = ? AND up.place_id = ?"
            );
            $visitStatement->execute([$claims['sub'], $placeId]);
            $userPlace = $visitStatement->fetch();
            if ($userPlace) {
                $visitStatus = $userPlace['status'];
                $lastVisitedAt = $userPlace['lastVisitedAt'];
                $visitCount = (int) $userPlace['visitCount'];
            }
            $ratingStatement = $this->db->prepare('SELECT score FROM place_ratings WHERE user_id = ? AND place_id = ?');
            $ratingStatement->execute([$claims['sub'], $placeId]);
            $rating = $ratingStatement->fetchColumn();
            $myRating = $rating === false ? null : (int) $rating;
            $groupStatement = $this->db->prepare(
                'SELECT description FROM group_places
                  WHERE group_id = ? AND place_id = ? AND has_description = 1'
            );
            $groupStatement->execute([$groupId, $placeId]);
            $groupPlace = $groupStatement->fetch();
            if ($groupPlace) {
                $place['description'] = $groupPlace['description'];
            }
        }
        unset($place['owner_id']);
        $place['latitude'] = (float) $place['latitude'];
        $place['longitude'] = (float) $place['longitude'];
        $place['hasAccommodation'] = (bool) $place['hasAccommodation'];
        $place['hasFood'] = (bool) $place['hasFood'];
        $place['averageRating'] = (float) $place['averageRating'];
        $place['ratingsCount'] = (int) $place['ratingsCount'];
        $place['visitStatus'] = $visitStatus;
        $place['canEdit'] = $claims !== null && $groupId !== null;
        $place['lastVisitedAt'] = $lastVisitedAt;
        $place['visitCount'] = $visitCount;
        $place['myRating'] = $myRating;
        $place['markerColor'] = $this->markerColor($visitStatus);
        $place['images'] = $imagesStatement->fetchAll();
        $group = $groupId !== null ? $this->requireGroup($groupId, $claims['sub']) : null;
        foreach ($place['images'] as &$image) {
            $image['canDelete'] = $claims !== null
                && ($image['added_by'] === $claims['sub'] || ($group !== null && $group['owner_id'] === $claims['sub']));
            unset($image['added_by']);
            $image['imageUrl'] = $this->imageUrl($image['imageUrl']);
        }
        unset($image);

        $this->respond(200, $place);
    }

    private function listCategories(): never
    {
        $statement = $this->db->query(
            "SELECT code, name, parent_code AS parentCode
               FROM place_categories
              ORDER BY (code = 'inne'), name, code"
        );
        $this->respond(200, ['items' => $statement->fetchAll()]);
    }

    private function currentRole(array $claims): string
    {
        $statement = $this->db->prepare('SELECT role FROM users WHERE id = ?');
        $statement->execute([$claims['sub']]);
        $role = $statement->fetchColumn();
        if ($role === false) {
            throw new ApiException(401, ['error' => 'UNAUTHORIZED']);
        }
        return $role;
    }

    private function requireAdmin(): void
    {
        if ($this->currentRole($this->requireAuth()) !== 'admin') {
            throw new ApiException(403, ['error' => 'ADMIN_REQUIRED']);
        }
    }

    private function categoryName(array $body, array $allowedFields = ['name']): string
    {
        $name = $body['name'] ?? null;
        if (array_diff(array_keys($body), $allowedFields) !== [] || !is_string($name) ||
            ($name = trim($name)) === '' || $this->characterLength($name) > 150) {
            $this->invalidRequest(['name' => 'Podaj nazwę kategorii o długości do 150 znaków.']);
        }
        return $name;
    }

    private function createCategory(array $body): never
    {
        $this->requireAdmin();
        $name = $this->categoryName($body, ['name', 'parentCode']);
        $parentCode = $body['parentCode'] ?? null;
        if ($parentCode !== null && (!is_string($parentCode) || $parentCode === '')) {
            $this->invalidRequest(['parentCode' => 'Wybierz istniejącą kategorię nadrzędną.']);
        }
        $code = 'cat_' . $this->uuid();
        $this->db->beginTransaction();
        try {
            if ($parentCode !== null) {
                $parent = $this->db->prepare(
                    'SELECT parent_code FROM place_categories WHERE code = ? LOCK IN SHARE MODE'
                );
                $parent->execute([$parentCode]);
                $row = $parent->fetch();
                if (!$row || $row['parent_code'] !== null) {
                    $this->invalidRequest(['parentCode' => 'Wybierz istniejącą kategorię nadrzędną.']);
                }
            }
            $this->db->prepare('INSERT INTO place_categories (code, name, parent_code) VALUES (?, ?, ?)')
                ->execute([$code, $name, $parentCode]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        $this->respond(201, ['code' => $code, 'name' => $name, 'parentCode' => $parentCode]);
    }

    private function renameCategory(string $code, array $body): never
    {
        $this->requireAdmin();
        $name = $this->categoryName($body);
        $statement = $this->db->prepare('UPDATE place_categories SET name = ? WHERE code = ?');
        $statement->execute([$name, $code]);
        if ($statement->rowCount() === 0) {
            $check = $this->db->prepare('SELECT code FROM place_categories WHERE code = ?');
            $check->execute([$code]);
            if (!$check->fetch()) {
                throw new ApiException(404, ['error' => 'CATEGORY_NOT_FOUND']);
            }
        }
        $this->respond(200, ['code' => $code, 'name' => $name]);
    }

    private function deleteCategory(string $code): never
    {
        $this->requireAdmin();
        try {
            $statement = $this->db->prepare('DELETE FROM place_categories WHERE code = ?');
            $statement->execute([$code]);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1451) {
                throw new ApiException(409, ['error' => 'CATEGORY_IN_USE']);
            }
            throw $error;
        }
        if ($statement->rowCount() === 0) {
            throw new ApiException(404, ['error' => 'CATEGORY_NOT_FOUND']);
        }
        $this->respond(200, ['status' => 'deleted']);
    }

    private function createPlace(array $body): never
    {
        $claims = $this->requireAuth();
        $groupId = $this->activeGroup($claims, true);
        $operationId = $this->syncOperationId();
        $visibility = $body['visibility'] ?? 'public';
        $confirmDistinct = $body['confirmDistinct'] ?? false;
        $hasVisitSelection = array_key_exists('visited', $body);
        $visited = $body['visited'] ?? null;
        $hasVisitStatus = array_key_exists('visitStatus', $body);
        $visitStatus = $body['visitStatus'] ?? null;

        if (
            !is_bool($confirmDistinct) ||
            ($hasVisitSelection && !is_bool($visited)) ||
            ($hasVisitStatus && !in_array($visitStatus, ['planned', 'visited', 'avoid'], true)) ||
            ($hasVisitSelection && $hasVisitStatus &&
                $visited !== in_array($visitStatus, ['visited', 'avoid'], true)) ||
            $visibility !== 'public'
        ) {
            $this->invalidRequest(['place' => 'Miejsce musi być publiczne; sprawdź format pól.']);
        }
        $selectedStatus = $hasVisitStatus ? $visitStatus : ($hasVisitSelection ? ($visited ? 'visited' : 'planned') : null);
        $visitedAt = $this->offlineVisitTime($body, $selectedStatus);

        $id = $this->uuid();
        $status = 'approved';
        $lastVisitedAt = null;
        $this->db->beginTransaction();
        try {
            $this->lockGroup($groupId);
            $this->requireGroup($groupId, $claims['sub']);
            $replay = $this->reserveSyncOperation($claims['sub'], $operationId, [
                'operation' => 'create_place', 'group' => $groupId, 'body' => $body,
            ]);
            if ($replay !== null) {
                $this->db->commit();
                $this->respond($replay['status'], $replay['body']);
            }
            $data = $this->validatePlaceData($body);
            if (!$confirmDistinct) {
                $this->assertDistinctPublicPlace($data['name'], $data['latitude'], $data['longitude']);
            }
            $this->lockCategory($data['category']);
            $statement = $this->db->prepare(
                'INSERT INTO places
                    (id, owner_id, name, normalized_name, description, address, category,
                     latitude, longitude, has_accommodation, has_food, visibility, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $id,
                $claims['sub'],
                $data['name'],
                $this->normalizeName($data['name']),
                null,
                $data['address'],
                $data['category'],
                $data['latitude'],
                $data['longitude'],
                $data['hasAccommodation'] ? 1 : 0,
                $data['hasFood'] ? 1 : 0,
                $visibility,
                $status,
            ]);
            $this->db->prepare(
                'INSERT INTO group_places (group_id, place_id, description, has_description) VALUES (?, ?, ?, 1)'
            )->execute([$groupId, $id, $data['description']]);
            if ($hasVisitSelection || $hasVisitStatus) {
                $lastVisitedAt = $this->saveUserPlaceStatus($claims['sub'], $id, $selectedStatus, true, $visitedAt);
            } else {
                $this->db->prepare("INSERT INTO user_places (user_id, place_id, status) VALUES (?, ?, 'planned')")
                    ->execute([$claims['sub'], $id]);
            }
            $response = ['id' => $id, 'status' => $status, 'visibility' => $visibility];
            if ($hasVisitSelection || $hasVisitStatus) {
                $response['visitStatus'] = $selectedStatus;
                $response['lastVisitedAt'] = $lastVisitedAt;
            }
            $this->completeSyncOperation($claims['sub'], $operationId, 201, $response);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        $this->respond(201, $response);
    }

    private function validatePlaceData(array $body): array
    {
        $name = $body['name'] ?? null;
        $category = $body['category'] ?? null;
        $latitude = $body['latitude'] ?? null;
        $longitude = $body['longitude'] ?? null;
        $description = $body['description'] ?? null;
        $address = $body['address'] ?? null;
        $hasAccommodation = $body['hasAccommodation'] ?? false;
        $hasFood = $body['hasFood'] ?? false;
        if (!is_string($name) || ($name = trim($name)) === '' || $this->characterLength($name) < 2 || $this->characterLength($name) > 150) {
            $this->invalidRequest(['name' => 'Nazwa musi mieć od 2 do 150 znaków.']);
        }
        if (!is_string($category) || ($category = trim($category)) === '' || $this->characterLength($category) < 2 || $this->characterLength($category) > 64) {
            $this->invalidRequest(['category' => 'Kategoria musi mieć od 2 do 64 znaków.']);
        }
        $categoryCheck = $this->db->prepare('SELECT code FROM place_categories WHERE code = ?');
        $categoryCheck->execute([$category]);
        if (!$categoryCheck->fetch()) {
            $this->invalidRequest(['category' => 'Wybierz istniejącą kategorię.']);
        }
        if (!is_numeric($latitude) || !is_numeric($longitude) || (float) $latitude < -90 || (float) $latitude > 90 || (float) $longitude < -180 || (float) $longitude > 180) {
            $this->invalidRequest(['coordinates' => 'Podaj poprawne współrzędne GPS.']);
        }
        if (
            ($description !== null && (!is_string($description) || $this->characterLength($description) > 10_000)) ||
            ($address !== null && (!is_string($address) || $this->characterLength($address) > 255)) ||
            !is_bool($hasAccommodation) ||
            !is_bool($hasFood)
        ) {
            $this->invalidRequest(['place' => 'Niektóre pola mają niepoprawny format.']);
        }

        return [
            'name' => $name,
            'category' => $category,
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
            'description' => $description,
            'address' => $address,
            'hasAccommodation' => $hasAccommodation,
            'hasFood' => $hasFood,
        ];
    }

    private function lockCategory(string $code): void
    {
        $statement = $this->db->prepare('SELECT code FROM place_categories WHERE code = ? LOCK IN SHARE MODE');
        $statement->execute([$code]);
        if (!$statement->fetch()) {
            $this->invalidRequest(['category' => 'Wybierz istniejącą kategorię.']);
        }
    }

    private function editPlace(string $placeId, array $body): never
    {
        $claims = $this->requireAuth();
        $groupId = $this->activeGroup($claims, true);
        $operationId = $this->syncOperationId();
        $fields = ['name', 'category', 'latitude', 'longitude', 'description', 'address', 'hasAccommodation', 'hasFood'];
        $allowed = array_merge($fields, [
            'visibility', 'confirmDistinct', 'visited', 'visitStatus', 'applyToShared', 'addToGroup',
            'syncBase', 'visitedAt',
        ]);
        if ($body === [] || array_diff(array_keys($body), $allowed) !== [] ||
            array_diff(array_keys($body), ['syncBase']) === []) {
            $this->invalidRequest(['place' => 'Podaj dozwolone pola do edycji.']);
        }
        $hasVisitSelection = array_key_exists('visited', $body);
        $visited = $body['visited'] ?? null;
        $hasVisitStatus = array_key_exists('visitStatus', $body);
        $visitStatus = $body['visitStatus'] ?? null;
        if (($body['visibility'] ?? 'public') !== 'public' ||
            !is_bool($body['confirmDistinct'] ?? false) ||
            ($body['applyToShared'] ?? false) !== false ||
            (array_key_exists('addToGroup', $body) && $body['addToGroup'] !== true) ||
            ($hasVisitSelection && !is_bool($visited)) ||
            ($hasVisitStatus && !in_array($visitStatus, ['planned', 'visited', 'avoid'], true)) ||
            ($hasVisitSelection && $hasVisitStatus)) {
            $this->invalidRequest(['place' => 'Niektóre pola mają niepoprawny format.']);
        }
        $selectedStatus = $hasVisitStatus ? $visitStatus : ($hasVisitSelection ? ($visited ? 'visited' : 'planned') : null);
        $visitedAt = $this->offlineVisitTime($body, $selectedStatus);

        $this->db->beginTransaction();
        try {
            $this->lockGroup($groupId);
            $this->requireGroup($groupId, $claims['sub']);
            $replay = $this->reserveSyncOperation($claims['sub'], $operationId, [
                'operation' => 'edit_place', 'group' => $groupId, 'place' => $placeId, 'body' => $body,
            ]);
            if ($replay !== null) {
                $this->db->commit();
                $this->respond($replay['status'], $replay['body']);
            }
            $statement = $this->db->prepare(
                "SELECT p.owner_id, p.visibility, p.status, " . self::PERSONAL_FIELDS_SQL . "
                   FROM places p
                   LEFT JOIN group_places gp ON gp.place_id = p.id AND gp.group_id = ?
                  WHERE p.id = ? FOR UPDATE"
            );
            $statement->execute([$groupId, $placeId]);
            $place = $statement->fetch();
            if (!$place || ($place['owner_id'] !== $claims['sub'] &&
                !($place['visibility'] === 'public' && $place['status'] === 'approved'))) {
                throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
            }
            $changes = array_intersect_key($body, array_flip($fields));
            if (array_key_exists('syncBase', $body)) {
                $current = [];
                foreach (array_keys($changes) as $field) {
                    $current[$field] = match ($field) {
                        'latitude', 'longitude' => (float) $place[$field],
                        'hasAccommodation', 'hasFood' => (bool) $place[$field],
                        default => $place[$field],
                    };
                }
                if ($hasVisitSelection || $hasVisitStatus) {
                    $current += $this->syncVisitSnapshot($claims['sub'], $placeId);
                }
                $this->assertSyncBase($body, $current);
            }
            if ($changes !== [] || ($body['addToGroup'] ?? false)) {
                $this->db->prepare(
                    'INSERT INTO group_places (group_id, place_id) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE group_id = group_id'
                )->execute([$groupId, $placeId]);
            }
            if ($hasVisitSelection) {
                $lastVisitedAt = $this->saveUserPlaceStatus(
                    $claims['sub'], $placeId, $visited ? 'visited' : 'planned', true, $visitedAt
                );
            } elseif ($hasVisitStatus) {
                $current = $this->db->prepare(
                    'SELECT status FROM user_places WHERE user_id = ? AND place_id = ? FOR UPDATE'
                );
                $current->execute([$claims['sub'], $placeId]);
                $currentStatus = $current->fetch()['status'] ?? null;
                $recordVisit = in_array($visitStatus, ['visited', 'avoid'], true) &&
                    !in_array($currentStatus, ['visited', 'avoid'], true);
                if ($visitedAt !== null && !$recordVisit) {
                    $this->invalidRequest(['visitedAt' => 'Ta zmiana statusu nie dodaje wizyty.']);
                }
                $lastVisitedAt = $this->saveUserPlaceStatus($claims['sub'], $placeId, $visitStatus, $recordVisit, $visitedAt);
            } else {
                $this->db->prepare("INSERT INTO user_places (user_id, place_id, status) VALUES (?, ?, 'planned')
                    ON DUPLICATE KEY UPDATE user_id = user_id")->execute([$claims['sub'], $placeId]);
                $lastVisitedAt = null;
            }
            if ($changes !== []) {
                $existing = [
                    'name' => $place['name'],
                    'category' => $place['category'],
                    'latitude' => (float) $place['latitude'],
                    'longitude' => (float) $place['longitude'],
                    'description' => $place['description'],
                    'address' => $place['address'],
                    'hasAccommodation' => (bool) $place['hasAccommodation'],
                    'hasFood' => (bool) $place['hasFood'],
                ];
                $data = $this->validatePlaceData(array_replace($existing, $changes));
                if (array_key_exists('category', $changes)) {
                    $this->lockCategory($data['category']);
                }
                if (array_key_exists('description', $changes)) {
                    $this->db->prepare(
                        'UPDATE group_places SET description = ?, has_description = 1
                          WHERE group_id = ? AND place_id = ?'
                    )->execute([$data['description'], $groupId, $placeId]);
                }
                $columns = [
                    'name' => 'name', 'category' => 'category', 'latitude' => 'latitude',
                    'longitude' => 'longitude', 'address' => 'address',
                    'hasAccommodation' => 'has_accommodation', 'hasFood' => 'has_food',
                ];
                $updates = [];
                $values = [];
                foreach ($columns as $field => $column) {
                    if (array_key_exists($field, $changes)) {
                        $updates[] = $column . ' = ?';
                        $values[] = is_bool($data[$field]) ? (int) $data[$field] : $data[$field];
                        if ($field === 'name') {
                            $updates[] = 'normalized_name = ?';
                            $values[] = $this->normalizeName($data['name']);
                        }
                    }
                }
                if ($updates !== []) {
                    $values[] = $placeId;
                    $this->db->prepare('UPDATE places SET ' . implode(', ', $updates) . ' WHERE id = ?')
                        ->execute($values);
                }
            }
            $response = [
                'id' => $placeId,
                'status' => $place['status'],
                'visibility' => $place['visibility'],
                'copied' => false,
            ];
            if ($hasVisitSelection) {
                $response['visitStatus'] = $visited ? 'visited' : 'planned';
                $response['lastVisitedAt'] = $lastVisitedAt;
            } elseif ($hasVisitStatus) {
                $response['visitStatus'] = $visitStatus;
                $response['lastVisitedAt'] = $lastVisitedAt;
            }
            $this->completeSyncOperation($claims['sub'], $operationId, 200, $response);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        $this->respond(200, $response);
    }

    private function myPlaces(): never
    {
        $claims = $this->requireAuth();
        $groupId = $this->activeGroup($claims, true);
        $status = $_GET['status'] ?? null;
        if ($status !== null && !in_array($status, ['planned', 'visited', 'avoid'], true)) {
            $this->invalidRequest(['status' => 'Dozwolone wartości to planned, visited lub avoid.']);
        }

        $userSql = $this->db->quote($claims['sub']);
        $sql = 'SELECT p.id, ' . self::PERSONAL_FIELDS_SQL . ',
                       up.status AS visitStatus, up.updated_at AS updatedAt,
                       ' . self::LAST_VISITED_SQL . ' AS lastVisitedAt,
                       ' . self::VISIT_COUNT_SQL . ' AS visitCount,
                       (SELECT score FROM place_ratings own_rating
                         WHERE own_rating.user_id = ' . $userSql . ' AND own_rating.place_id = p.id) AS myRating,
                       ' . self::PERSONAL_IMAGE_SQL . ' AS thumbnailUrl
                  FROM places p
                  LEFT JOIN user_places up ON up.place_id = p.id AND up.user_id = ?
                  LEFT JOIN group_places gp ON gp.place_id = p.id AND gp.group_id = ?
                 WHERE (up.user_id IS NOT NULL OR gp.group_id IS NOT NULL)
                   AND ((p.visibility = \'public\' AND p.status = \'approved\') OR p.owner_id = ?)';
        $parameters = [$claims['sub'], $groupId, $claims['sub']];
        if ($status !== null) {
            $sql .= ' AND up.status = ?';
            $parameters[] = $status;
        }
        $sql .= ' ORDER BY up.updated_at DESC';
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        $items = $statement->fetchAll();
        foreach ($items as &$item) {
            $item['latitude'] = (float) $item['latitude'];
            $item['longitude'] = (float) $item['longitude'];
            $item['hasAccommodation'] = (bool) $item['hasAccommodation'];
            $item['hasFood'] = (bool) $item['hasFood'];
            $item['visitCount'] = (int) $item['visitCount'];
            $item['myRating'] = $item['myRating'] === null ? null : (int) $item['myRating'];
            $item['markerColor'] = $this->markerColor($item['visitStatus']);
            $item['thumbnailUrl'] = $this->imageUrl($item['thumbnailUrl']);
        }
        unset($item);

        $this->respond(200, ['items' => $items]);
    }

    private function updateUserPlace(string $placeId, array $body): never
    {
        $claims = $this->requireAuth();
        $groupId = $this->activeGroup($claims, true);
        $operationId = $this->syncOperationId();
        $status = $body['status'] ?? null;
        if (!in_array($status, ['planned', 'visited', 'avoid'], true)) {
            $this->invalidRequest(['status' => 'Dozwolone wartości to planned, visited lub avoid.']);
        }
        $visitedAt = $this->offlineVisitTime($body, $status);

        $statement = $this->db->prepare(
            "SELECT id FROM places
              WHERE id = ? AND ((visibility = 'public' AND status = 'approved') OR owner_id = ?)
              LIMIT 1"
        );
        $statement->execute([$placeId, $claims['sub']]);
        if (!$statement->fetch()) {
            throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
        }

        $this->db->beginTransaction();
        try {
            $this->lockGroup($groupId);
            $this->requireGroup($groupId, $claims['sub']);
            $replay = $this->reserveSyncOperation($claims['sub'], $operationId, [
                'operation' => 'visit', 'group' => $groupId, 'place' => $placeId, 'body' => $body,
            ]);
            if ($replay === null) {
                $this->lockAccessiblePlace($placeId, $claims['sub']);
                if (array_key_exists('syncBase', $body)) {
                    $this->assertSyncBase($body, $this->syncVisitSnapshot($claims['sub'], $placeId));
                }
                $lastVisitedAt = $this->saveUserPlaceStatus($claims['sub'], $placeId, $status, true, $visitedAt);
                $response = ['placeId' => $placeId, 'status' => $status, 'lastVisitedAt' => $lastVisitedAt];
                $this->completeSyncOperation($claims['sub'], $operationId, 200, $response);
            } else {
                $response = $replay['body'];
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        $this->respond(200, $response);
    }

    private function saveUserPlaceStatus(
        string $userId,
        string $placeId,
        string $status,
        bool $recordVisit = true,
        ?string $visitedAt = null
    ): ?string
    {
        $statement = $this->db->prepare(
            'INSERT INTO user_places (user_id, place_id, status) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE
               updated_at = CASE
                 WHEN status <> VALUES(status) OR VALUES(status) IN (\'visited\', \'avoid\')
                 THEN CURRENT_TIMESTAMP ELSE updated_at END,
               status = VALUES(status)'
        );
        $statement->execute([$userId, $placeId, $status]);
        if ($recordVisit && in_array($status, ['visited', 'avoid'], true)) {
            $insert = $this->db->prepare(
                'INSERT INTO place_visits (id, user_id, place_id, visited_at) VALUES (?, ?, ?, COALESCE(?, UTC_TIMESTAMP(6)))'
            );
            $insert->execute([$this->uuid(), $userId, $placeId, $visitedAt]);
        }
        $latest = $this->db->prepare(
            "SELECT DATE_FORMAT(MAX(visited_at), '%Y-%m-%dT%H:%i:%s.%fZ') AS lastVisitedAt
               FROM place_visits WHERE user_id = ? AND place_id = ?"
        );
        $latest->execute([$userId, $placeId]);
        return $latest->fetch()['lastVisitedAt'];
    }

    private function visitHistory(string $placeId): never
    {
        $claims = $this->requireAuth();
        $this->requirePlaceAccessible($placeId, $claims['sub']);
        $limit = $this->queryInt('limit', 1, 100, 50);
        $offset = $this->queryInt('offset', 0, 1_000_000, 0);
        $statement = $this->db->prepare(
            "SELECT id, DATE_FORMAT(visited_at, '%Y-%m-%dT%H:%i:%s.%fZ') AS visitedAt
               FROM place_visits WHERE user_id = ? AND place_id = ?
              ORDER BY visited_at DESC, id DESC LIMIT ? OFFSET ?"
        );
        $this->execute($statement, [$claims['sub'], $placeId, $limit + 1, $offset]);
        $items = $statement->fetchAll();
        $hasMore = count($items) > $limit;
        if ($hasMore) {
            array_pop($items);
        }
        $this->respond(200, ['items' => $items, 'limit' => $limit, 'offset' => $offset, 'hasMore' => $hasMore]);
    }

    private function addImage(string $placeId, array $body, string $contentType, string $scriptDirectory): never
    {
        $claims = $this->requireAuth();
        $groupId = $this->activeGroup($claims, true);
        $this->requirePlaceAccessible($placeId, $claims['sub']);
        if ($contentType === 'multipart/form-data') {
            $this->uploadImage($placeId, $claims['sub'], $groupId, $body, $scriptDirectory);
        }

        $this->invalidRequest(['image' => 'Prześlij zdjęcie jako multipart/form-data w polu image.']);
    }

    private function uploadImage(string $placeId, string $userId, string $groupId, array $body, string $scriptDirectory): never
    {
        $operationId = $this->syncOperationId();
        $caption = $body['caption'] ?? null;
        if ($caption !== null && (!is_string($caption) || $this->characterLength($caption) > 255)) {
            $this->invalidRequest(['caption' => 'Podpis zdjęcia może mieć maksymalnie 255 znaków.']);
        }
        $file = $_FILES['image'] ?? null;
        if ($file === null && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 10 * 1024 * 1024 && $_POST === [] && $_FILES === []) {
            throw new ApiException(413, ['error' => 'IMAGE_TOO_LARGE']);
        }
        if (!is_array($file) || !isset($file['error']) || !is_int($file['error'])) {
            $this->invalidRequest(['image' => 'Prześlij jeden plik w polu image.']);
        }
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new ApiException(413, ['error' => 'IMAGE_TOO_LARGE']);
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            if (in_array($file['error'], [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], true)) {
                throw new RuntimeException('Image upload failed with PHP upload error ' . $file['error']);
            }
            $this->invalidRequest(['image' => 'Nie udało się przesłać zdjęcia.']);
        }
        $tmpName = $file['tmp_name'] ?? null;
        $size = $file['size'] ?? null;
        if (!is_string($tmpName) || !is_uploaded_file($tmpName) || !is_int($size) || $size < 1) {
            $this->invalidRequest(['image' => 'Prześlij poprawny plik zdjęcia.']);
        }
        if ($size > 10 * 1024 * 1024) {
            throw new ApiException(413, ['error' => 'IMAGE_TOO_LARGE']);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpName);
        $imageInfo = @getimagesize($tmpName);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || $imageInfo === false || $imageInfo['mime'] !== $mime) {
            $this->invalidRequest(['image' => 'Dozwolone są zdjęcia JPEG, PNG i WebP.']);
        }
        $fileHash = $operationId !== null ? hash_file('sha256', $tmpName) : null;
        if ($operationId !== null && $fileHash === false) {
            throw new RuntimeException('Could not hash uploaded image.');
        }

        $imageId = $this->uuid();
        $directory = $this->userImageDirectory($userId);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create image storage directory.');
        }
        $path = $directory . DIRECTORY_SEPARATOR . $imageId;
        if (!move_uploaded_file($tmpName, $path)) {
            throw new RuntimeException('Could not store uploaded image.');
        }
        try {
            $this->db->beginTransaction();
            $this->lockGroup($groupId);
            $this->requireGroup($groupId, $userId);
            $replay = $this->reserveSyncOperation($userId, $operationId, [
                'operation' => 'image', 'group' => $groupId, 'place' => $placeId,
                'caption' => $caption, 'fileHash' => $fileHash,
            ]);
            if ($replay !== null) {
                $this->db->commit();
                if (!unlink($path)) {
                    throw new RuntimeException('Could not remove duplicate uploaded image: ' . $path);
                }
                $this->respond($replay['status'], $replay['body']);
            }
            $this->lockAccessiblePlace($placeId, $userId);
            $this->db->prepare("INSERT INTO user_places (user_id, place_id, status) VALUES (?, ?, 'planned')
                ON DUPLICATE KEY UPDATE user_id = user_id")->execute([$userId, $placeId]);
            $statement = $this->db->prepare(
                'INSERT INTO place_images (id, place_id, added_by, image_url, caption) VALUES (?, ?, ?, ?, ?)'
            );
            $statement->execute([$imageId, $placeId, $userId, 'local:' . $imageId, $caption]);
            $this->db->prepare(
                'INSERT INTO group_places (group_id, place_id) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE group_id = group_id'
            )->execute([$groupId, $placeId]);
            $this->db->prepare('INSERT INTO group_images (group_id, image_id) VALUES (?, ?)')
                ->execute([$groupId, $imageId]);
            $response = [
                'id' => $imageId,
                'imageUrl' => $scriptDirectory . '/api/v1/images/' . $imageId,
            ];
            $this->completeSyncOperation($userId, $operationId, 201, $response);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if (!unlink($path)) {
                error_log('Could not remove uploaded image after database error: ' . $path);
            }
            throw $error;
        }
        $this->respond(201, $response);
    }

    private function deleteImage(string $imageId): never
    {
        $claims = $this->requireAuth();
        $user = $claims['sub'];
        $groupId = $this->activeGroup($claims, true);
        $this->db->beginTransaction();
        try {
            $this->lockGroup($groupId);
            $group = $this->requireGroup($groupId, $user);
            $statement = $this->db->prepare(
                'SELECT i.id, i.added_by, i.image_url FROM place_images i
                 JOIN group_images gi ON gi.image_id = i.id
                 WHERE i.id = ? AND gi.group_id = ? FOR UPDATE'
            );
            $statement->execute([$imageId, $groupId]);
            $image = $statement->fetch();
            if (!$image) {
                throw new ApiException(404, ['error' => 'IMAGE_NOT_FOUND']);
            }
            if ($image['added_by'] !== $user && $group['owner_id'] !== $user) {
                throw new ApiException(403, ['error' => 'IMAGE_DELETE_FORBIDDEN']);
            }
            $this->db->prepare('DELETE FROM place_images WHERE id = ?')->execute([$imageId]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        if ($image['image_url'] === 'local:' . $imageId) {
            $paths = [
                $this->userImageDirectory($image['added_by']) . DIRECTORY_SEPARATOR . $imageId,
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . $imageId,
            ];
            foreach ($paths as $path) {
                if (is_file($path) && !unlink($path)) {
                    error_log('Could not remove deleted image: ' . $path);
                    throw new ApiException(500, ['error' => 'IMAGE_CLEANUP_FAILED', 'imageDeleted' => true]);
                }
            }
        }
        http_response_code(204);
        header('Cache-Control: no-store');
        exit;
    }

    private function getUploadedImage(string $imageId): never
    {
        $claims = $this->requireAuth();
        $groupId = $this->activeGroup($claims, true);
        $statement = $this->db->prepare(
            "SELECT i.id, i.added_by
               FROM place_images i JOIN group_images gi ON gi.image_id = i.id
              WHERE i.id = ? AND i.image_url = ? AND gi.group_id = ?
              LIMIT 1"
        );
        $statement->execute([$imageId, 'local:' . $imageId, $groupId]);
        $image = $statement->fetch();
        if (!$image) {
            throw new ApiException(404, ['error' => 'IMAGE_NOT_FOUND']);
        }
        $path = $this->userImageDirectory($image['added_by']) . DIRECTORY_SEPARATOR . $imageId;
        if (!is_file($path)) {
            $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . $imageId;
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Stored image is missing or unreadable: ' . $imageId);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException('Stored image has an invalid MIME type: ' . $imageId);
        }
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . filesize($path));
        if (readfile($path) === false) {
            error_log('Could not read stored image: ' . $imageId);
        }
        exit;
    }

    private function ratePlace(string $placeId, array $body): never
    {
        $claims = $this->requireAuth();
        $groupId = $this->activeGroup($claims, true);
        $operationId = $this->syncOperationId();
        $score = $body['score'] ?? null;
        if (!is_int($score) || $score < 1 || $score > 5) {
            $this->invalidRequest(['score' => 'Ocena musi być liczbą całkowitą od 1 do 5.']);
        }
        $statement = $this->db->prepare(
            "SELECT id FROM places
              WHERE id = ? AND visibility = 'public' AND status = 'approved'
              LIMIT 1"
        );
        $statement->execute([$placeId]);
        if (!$statement->fetch()) {
            throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
        }

        $this->db->beginTransaction();
        try {
            $this->lockGroup($groupId);
            $this->requireGroup($groupId, $claims['sub']);
            $replay = $this->reserveSyncOperation($claims['sub'], $operationId, [
                'operation' => 'rating', 'group' => $groupId, 'place' => $placeId, 'body' => $body,
            ]);
            if ($replay === null) {
                $this->lockAccessiblePlace($placeId, $claims['sub'], true);
                if (array_key_exists('syncBase', $body)) {
                    $currentRating = $this->db->prepare(
                        'SELECT score FROM place_ratings WHERE user_id = ? AND place_id = ? FOR UPDATE'
                    );
                    $currentRating->execute([$claims['sub'], $placeId]);
                    $rating = $currentRating->fetchColumn();
                    $this->assertSyncBase($body, ['myRating' => $rating === false ? null : (int) $rating]);
                }
                $statement = $this->db->prepare(
                    'INSERT INTO place_ratings (user_id, place_id, score) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE score = VALUES(score)'
                );
                $statement->execute([$claims['sub'], $placeId, $score]);
                $response = ['placeId' => $placeId, 'score' => $score];
                $this->completeSyncOperation($claims['sub'], $operationId, 200, $response);
            } else {
                $response = $replay['body'];
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        $this->respond(200, $response);
    }

    private function reviewPlace(string $placeId, array $body): never
    {
        $this->requireAdmin();
        $status = $body['status'] ?? null;
        if (!in_array($status, ['approved', 'rejected'], true)) {
            $this->invalidRequest(['status' => 'Dozwolone wartości to approved lub rejected.']);
        }
        $statement = $this->db->prepare(
            "UPDATE places SET status = ? WHERE id = ? AND visibility = 'public'"
        );
        $statement->execute([$status, $placeId]);
        if ($statement->rowCount() === 0) {
            $check = $this->db->prepare("SELECT id FROM places WHERE id = ? AND visibility = 'public'");
            $check->execute([$placeId]);
            if (!$check->fetch()) {
                throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
            }
        }
        $this->respond(200, ['id' => $placeId, 'status' => $status]);
    }

    private function assertDistinctPublicPlace(string $name, float $latitude, float $longitude, ?string $excludePlaceId = null): void
    {
        $candidates = $this->nearbyCandidates($latitude, $longitude, $excludePlaceId);
        $normalizedName = $this->normalizeName($name);
        $sameName = array_values(array_filter(
            $candidates,
            fn (array $candidate): bool => $this->normalizeName($candidate['name']) === $normalizedName
        ));
        if ($sameName !== []) {
            throw new ApiException(409, [
                'error' => 'POSSIBLE_DUPLICATES',
                'message' => 'Sprawdź, czy to miejsce już istnieje.',
                'candidates' => $sameName,
            ]);
        }
        if ($candidates !== []) {
            throw new ApiException(409, [
                'error' => 'NEARBY_PLACES_REQUIRE_CONFIRMATION',
                'message' => 'W pobliżu są już inne miejsca. Potwierdź, że dodajesz nowe miejsce.',
                'candidates' => $candidates,
            ]);
        }
    }

    private function nearbyCandidates(float $latitude, float $longitude, ?string $excludePlaceId = null): array
    {
        $latitudeDelta = 100 / 111_320;
        $longitudeDelta = 100 / (111_320 * max(abs(cos(deg2rad($latitude))), 0.01));
        $statement = $this->db->prepare(
            "SELECT id, name, address, category, latitude, longitude
               FROM places
              WHERE visibility = 'public'
                AND status IN ('pending', 'approved')
                AND latitude BETWEEN ? AND ?
                AND longitude BETWEEN ? AND ?"
        );
        $statement->execute([
            $latitude - $latitudeDelta,
            $latitude + $latitudeDelta,
            $longitude - $longitudeDelta,
            $longitude + $longitudeDelta,
        ]);
        $candidates = [];
        foreach ($statement->fetchAll() as $place) {
            if ($place['id'] === $excludePlaceId) {
                continue;
            }
            $distance = $this->distanceMeters(
                $latitude,
                $longitude,
                (float) $place['latitude'],
                (float) $place['longitude']
            );
            if ($distance <= 100) {
                $candidates[] = [
                    'id' => $place['id'],
                    'name' => $place['name'],
                    'address' => $place['address'],
                    'category' => $place['category'],
                    'distanceMeters' => (int) round($distance),
                ];
            }
        }
        usort($candidates, fn (array $a, array $b): int => $a['distanceMeters'] <=> $b['distanceMeters']);
        return $candidates;
    }

    private function requirePlaceAccessible(string $placeId, string $userId): void
    {
        $statement = $this->db->prepare(
            "SELECT id FROM places
              WHERE id = ? AND ((visibility = 'public' AND status = 'approved') OR owner_id = ?)
              LIMIT 1"
        );
        $statement->execute([$placeId, $userId]);
        if (!$statement->fetch()) {
            throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
        }
    }

    private function requireAuth(): array
    {
        $claims = $this->optionalAuth();
        if ($claims === null) {
            throw new ApiException(401, ['error' => 'UNAUTHORIZED']);
        }
        return $claims;
    }

    private function optionalAuth(): ?array
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ($header === '') {
            return null;
        }
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $match) !== 1) {
            throw new ApiException(401, ['error' => 'INVALID_OR_EXPIRED_TOKEN']);
        }
        $claims = Jwt::verify($match[1], $this->jwtSecret);
        if ($claims === null) {
            throw new ApiException(401, ['error' => 'INVALID_OR_EXPIRED_TOKEN']);
        }
        $statement = $this->db->prepare('SELECT auth_version FROM users WHERE id = ?');
        $statement->execute([$claims['sub']]);
        $version = $statement->fetchColumn();
        $tokenVersion = $claims['authVersion'] ?? 0;
        if ($version === false || !is_int($tokenVersion) || $tokenVersion !== (int) $version) {
            throw new ApiException(401, ['error' => 'INVALID_OR_EXPIRED_TOKEN']);
        }
        return $claims;
    }

    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            return [];
        }
        try {
            $body = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiException(400, ['error' => 'INVALID_JSON']);
        }
        if (!$body instanceof stdClass) {
            throw new ApiException(400, ['error' => 'INVALID_JSON']);
        }
        return get_object_vars($body);
    }

    private function syncCapabilities(): never
    {
        $claims = $this->requireAuth();
        $this->activeGroup($claims, true);
        $this->db->query('SELECT operation_id FROM sync_operations LIMIT 0');
        $this->respond(200, [
            'version' => 1,
            'idempotency' => true,
            'conflictDetection' => true,
            'offlineVisitTime' => true,
        ]);
    }

    private function syncVisitSnapshot(string $userId, string $placeId): array
    {
        $status = $this->db->prepare('SELECT status FROM user_places WHERE user_id = ? AND place_id = ? FOR UPDATE');
        $status->execute([$userId, $placeId]);
        $currentStatus = $status->fetchColumn();
        $count = $this->db->prepare('SELECT COUNT(*) FROM place_visits WHERE user_id = ? AND place_id = ? FOR UPDATE');
        $count->execute([$userId, $placeId]);
        return [
            'visitStatus' => $currentStatus === false ? null : $currentStatus,
            'visitCount' => (int) $count->fetchColumn(),
        ];
    }

    private function assertSyncBase(array $body, array $current): void
    {
        if (!array_key_exists('syncBase', $body)) {
            return;
        }
        if (!$body['syncBase'] instanceof stdClass) {
            $this->invalidRequest(['syncBase' => 'Podaj poprawny stan bazowy synchronizacji.']);
        }
        $base = get_object_vars($body['syncBase']);
        if (array_diff(array_keys($base), array_keys($current)) !== [] ||
            array_diff(array_keys($current), array_keys($base)) !== []) {
            $this->invalidRequest(['syncBase' => 'Stan bazowy musi zawierać wszystkie zmieniane pola.']);
        }
        $conflicts = [];
        foreach ($current as $field => $value) {
            $expected = $base[$field];
            $valid = match ($field) {
                'latitude', 'longitude' => (is_int($expected) || is_float($expected)) && is_finite((float) $expected),
                'hasAccommodation', 'hasFood' => is_bool($expected),
                'name', 'category' => is_string($expected),
                'description', 'address' => $expected === null || is_string($expected),
                'visitStatus' => $expected === null || in_array($expected, ['planned', 'visited', 'avoid'], true),
                'visitCount' => is_int($expected) && $expected >= 0,
                'myRating' => $expected === null || (is_int($expected) && $expected >= 1 && $expected <= 5),
                default => false,
            };
            if (!$valid) {
                $this->invalidRequest(['syncBase' => 'Nieprawidłowa wartość pola ' . $field . '.']);
            }
            if (($field === 'latitude' || $field === 'longitude') && $expected !== null) {
                $expected = (float) $expected;
            }
            if ($expected !== $value) {
                $conflicts[$field] = ['base' => $expected, 'current' => $value];
            }
        }
        if ($conflicts !== []) {
            throw new ApiException(409, ['error' => 'SYNC_CONFLICT', 'conflicts' => $conflicts]);
        }
    }

    private function offlineVisitTime(array $body, ?string $status): ?string
    {
        if (!array_key_exists('visitedAt', $body)) {
            return null;
        }
        $value = $body['visitedAt'];
        if (!in_array($status, ['visited', 'avoid'], true) || !is_string($value) ||
            preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?Z\z/', $value, $match) !== 1) {
            $this->invalidRequest(['visitedAt' => 'Podaj datę wizyty w formacie UTC ISO 8601.']);
        }
        $normalized = $match[1] . '.' . str_pad($match[2] ?? '', 6, '0') . 'Z';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $normalized, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) ||
            (int) $date->format('Y') < 1000) {
            $this->invalidRequest(['visitedAt' => 'Podaj poprawną datę wizyty.']);
        }
        return $date->format('Y-m-d H:i:s.u');
    }

    private function lockAccessiblePlace(string $placeId, string $userId, bool $publicOnly = false): void
    {
        $statement = $this->db->prepare(
            'SELECT owner_id, visibility, status FROM places WHERE id = ? FOR UPDATE'
        );
        $statement->execute([$placeId]);
        $place = $statement->fetch();
        if (!$place || !(($place['visibility'] === 'public' && $place['status'] === 'approved') ||
            (!$publicOnly && $place['owner_id'] === $userId))) {
            throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
        }
    }

    private function syncOperationId(): ?string
    {
        $id = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
        if ($id === null) {
            return null;
        }
        if (!is_string($id) ||
            preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $id) !== 1) {
            throw new ApiException(400, ['error' => 'INVALID_IDEMPOTENCY_KEY']);
        }
        return $id;
    }

    private function reserveSyncOperation(string $userId, ?string $operationId, array $request): ?array
    {
        if ($operationId === null) {
            return null;
        }
        $hash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
        $this->db->prepare(
            'INSERT INTO sync_operations (user_id, operation_id, request_hash) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE operation_id = operation_id'
        )->execute([$userId, $operationId, $hash]);
        $select = $this->db->prepare(
            'SELECT request_hash, response_status, response_json FROM sync_operations
              WHERE user_id = ? AND operation_id = ? FOR UPDATE'
        );
        $select->execute([$userId, $operationId]);
        $row = $select->fetch();
        if (!$row) {
            throw new RuntimeException('Could not reserve synchronization operation.');
        }
        if (!hash_equals($row['request_hash'], $hash)) {
            throw new ApiException(409, ['error' => 'IDEMPOTENCY_KEY_REUSED']);
        }
        if ($row['response_status'] === null) {
            return null;
        }
        $body = json_decode($row['response_json'], true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($body)) {
            throw new RuntimeException('Invalid synchronization operation response.');
        }
        return ['status' => (int) $row['response_status'], 'body' => $body];
    }

    private function completeSyncOperation(string $userId, ?string $operationId, int $status, array $body): void
    {
        if ($operationId === null) {
            return;
        }
        $statement = $this->db->prepare(
            'UPDATE sync_operations SET response_status = ?, response_json = ?
              WHERE user_id = ? AND operation_id = ? AND response_status IS NULL'
        );
        $statement->execute([$status, json_encode($body, JSON_THROW_ON_ERROR), $userId, $operationId]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Could not complete synchronization operation.');
        }
    }

    private function queryFloat(string $name, float $minimum, float $maximum): float
    {
        $value = $_GET[$name] ?? null;
        if (!is_string($value) || !is_numeric($value) || (float) $value < $minimum || (float) $value > $maximum) {
            $this->invalidRequest([$name => 'Podaj poprawną wartość liczbową.']);
        }
        return (float) $value;
    }

    private function querySearchText(string $name, int $maximumLength): ?string
    {
        if (!isset($_GET[$name])) {
            return null;
        }
        $value = $_GET[$name];
        if (!is_string($value) || trim($value) === '' || $this->characterLength($value) > $maximumLength) {
            $this->invalidRequest([$name => 'Podaj tekst wyszukiwania o prawidłowej długości.']);
        }
        return trim($value);
    }

    private function escapeLikePattern(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private function queryInt(string $name, int $minimum, int $maximum, int $default): int
    {
        if (!isset($_GET[$name])) {
            return $default;
        }
        if (!is_string($_GET[$name]) && !is_int($_GET[$name])) {
            $this->invalidRequest([$name => 'Wartość poza dozwolonym zakresem.']);
        }
        $value = filter_var($_GET[$name], FILTER_VALIDATE_INT);
        if ($value === false || $value < $minimum || $value > $maximum) {
            $this->invalidRequest([$name => 'Wartość poza dozwolonym zakresem.']);
        }
        return $value;
    }

    private function execute(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $index => $value) {
            $type = is_int($value) ? PDO::PARAM_INT : (is_null($value) ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $statement->bindValue($index + 1, $value, $type);
        }
        $statement->execute();
    }

    private function invalidRequest(array $details): never
    {
        throw new ApiException(400, ['error' => 'INVALID_REQUEST', 'details' => $details]);
    }

    private function normalizeName(string $name): string
    {
        return PlaceName::normalize($name);
    }

    private function markerColor(?string $visitStatus): string
    {
        return match ($visitStatus) {
            'visited' => 'green',
            'avoid' => 'red',
            default => 'gray',
        };
    }

    private function imageUrl(?string $url): ?string
    {
        if ($url !== null && str_starts_with($url, 'local:')) {
            $directory = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
            return $directory . '/api/v1/images/' . substr($url, 6);
        }
        return $url;
    }

    private function userImageDirectory(string $userId): string
    {
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $userId)) {
            throw new RuntimeException('Invalid user identifier for image storage.');
        }
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . $userId;
    }

    private function distanceMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $deltaLat = deg2rad($lat2 - $lat1);
        $deltaLon = deg2rad($lon2 - $lon1);
        $value = sin($deltaLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($deltaLon / 2) ** 2;
        return 2 * 6_371_000 * asin(sqrt($value));
    }

    private function characterLength(string $value): int
    {
        $count = preg_match_all('/./us', $value);
        return $count === false ? strlen($value) : $count;
    }

    private function uuid(): string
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

    private function respond(int $status, array $payload): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}

final class ApiException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly array $payload
    ) {
        parent::__construct((string) ($payload['error'] ?? 'API_ERROR'));
    }
}
