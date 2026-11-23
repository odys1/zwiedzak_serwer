<?php
declare(strict_types=1);

final class Api
{
    private const LAST_VISITED_SQL = "DATE_FORMAT(
        (SELECT MAX(v.visited_at) FROM place_visits v WHERE v.user_id = up.user_id AND v.place_id = p.id),
        '%Y-%m-%dT%H:%i:%s.%fZ'
    )";
    private const PERSONAL_FIELDS_SQL = "COALESCE(pp.name, p.name) AS name,
        CASE WHEN pp.user_id IS NULL THEN p.description ELSE pp.description END AS description,
        CASE WHEN pp.user_id IS NULL THEN p.address ELSE pp.address END AS address,
        COALESCE(pp.category, p.category) AS category,
        COALESCE(pp.latitude, p.latitude) AS latitude, COALESCE(pp.longitude, p.longitude) AS longitude,
        COALESCE(pp.has_accommodation, p.has_accommodation) AS hasAccommodation,
        COALESCE(pp.has_food, p.has_food) AS hasFood";
    private const PERSONAL_IMAGE_SQL = "(SELECT i.image_url FROM place_images i
        WHERE i.place_id = p.id AND i.added_by = up.user_id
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
            if ($method === 'GET' && $path === '/api/v1/categories') {
                $this->listCategories();
            }
            if ($method === 'GET' && $path === '/api/v1/places/search') {
                $this->searchPlaces();
            }
            if ($method === 'GET' && $path === '/api/v1/places/nearby') {
                $this->nearby();
            }
            if ($method === 'POST' && $path === '/api/v1/places') {
                $this->createPlace($body);
            }
            if ($method === 'GET' && $path === '/api/v1/me/places') {
                $this->myPlaces();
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
            'expiresIn' => 900,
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
            'SELECT id, password_hash, role FROM users WHERE email = ? LIMIT 1'
        );
        $statement->execute([strtolower(trim($email))]);
        $user = $statement->fetch();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            throw new ApiException(401, ['error' => 'INVALID_CREDENTIALS']);
        }

        $this->respond(200, [
            'accessToken' => Jwt::issue($user['id'], $user['role'], $this->jwtSecret),
            'tokenType' => 'Bearer',
            'expiresIn' => 900,
        ]);
    }

    private function nearby(): never
    {
        $claims = $this->optionalAuth();
        $latitude = $this->queryFloat('lat', -90, 90);
        $longitude = $this->queryFloat('lng', -180, 180);
        $radius = $this->queryInt('radiusMeters', 100, 300_000, 10_000);
        $limit = $this->queryInt('limit', 1, 100, 50);
        $latitudeDelta = $radius / 111_320;
        $longitudeDelta = $radius / (111_320 * max(abs(cos(deg2rad($latitude))), 0.01));

        $mine = $this->mineFilter($claims);
        $conditions = [
            $mine['visibility'],
            'COALESCE(pp.latitude, p.latitude) BETWEEN ? AND ?',
            'COALESCE(pp.longitude, p.longitude) BETWEEN ? AND ?',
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
                $conditions[] = 'COALESCE(pp.' . $column . ', p.' . $column . ') = ?';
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
                       ROUND(ST_Distance_Sphere(POINT(COALESCE(pp.longitude, p.longitude), COALESCE(pp.latitude, p.latitude)), POINT(?, ?))) AS distanceMeters,
                       ANY_VALUE(up.status) AS visitStatus,
                       ' . self::LAST_VISITED_SQL . ' AS lastVisitedAt,
                       ' . self::PERSONAL_IMAGE_SQL . ' AS thumbnailUrl,
                       COALESCE(AVG(r.score), 0) AS averageRating,
                       COUNT(r.user_id) AS ratingsCount
                  FROM places p
                  LEFT JOIN place_ratings r ON r.place_id = p.id
                  ' . $userPlacesJoin . '
                  LEFT JOIN place_personal_data pp ON pp.user_id = up.user_id AND pp.place_id = p.id
                 WHERE ' . implode(' AND ', $conditions) . '
                 GROUP BY p.id, up.status, up.user_id, pp.user_id, pp.place_id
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
            'membership' => "(up.user_id IS NOT NULL OR p.owner_id = $owner)",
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
            $conditions[] = "COALESCE(pp.name, p.name) LIKE ? ESCAPE '!'";
            $parameters[] = '%' . $this->escapeLikePattern($name) . '%';
        }
        if ($address !== null) {
            $conditions[] = "(CASE WHEN pp.user_id IS NULL THEN p.address ELSE pp.address END) LIKE ? ESCAPE '!'";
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
               LEFT JOIN place_personal_data pp ON pp.user_id = up.user_id AND pp.place_id = p.id
               LEFT JOIN place_ratings r ON r.place_id = p.id
              WHERE ' . implode(' AND ', $conditions) . '
              GROUP BY p.id, up.status, up.user_id, pp.user_id, pp.place_id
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
        $isOwner = ($claims['sub'] ?? null) === $place['owner_id'];
        if (!(($place['visibility'] === 'public' && $place['status'] === 'approved') || $isOwner)) {
            throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
        }

        $imagesStatement = $this->db->prepare(
            'SELECT id, image_url AS imageUrl, caption, created_at AS createdAt
               FROM place_images WHERE place_id = ? AND added_by = ? ORDER BY created_at'
        );
        $imagesStatement->execute([$placeId, $claims['sub'] ?? null]);
        $visitStatus = null;
        $lastVisitedAt = null;
        if ($claims !== null) {
            $visitStatement = $this->db->prepare(
                "SELECT up.status,
                        DATE_FORMAT((SELECT MAX(v.visited_at) FROM place_visits v
                            WHERE v.user_id = up.user_id AND v.place_id = up.place_id),
                            '%Y-%m-%dT%H:%i:%s.%fZ') AS lastVisitedAt
                   FROM user_places up WHERE up.user_id = ? AND up.place_id = ?"
            );
            $visitStatement->execute([$claims['sub'], $placeId]);
            $userPlace = $visitStatement->fetch();
            if ($userPlace) {
                $visitStatus = $userPlace['status'];
                $lastVisitedAt = $userPlace['lastVisitedAt'];
            }
            $personalStatement = $this->db->prepare(
                'SELECT name, description, address, category, latitude, longitude,
                        has_accommodation AS hasAccommodation, has_food AS hasFood
                   FROM place_personal_data WHERE user_id = ? AND place_id = ?'
            );
            $personalStatement->execute([$claims['sub'], $placeId]);
            $personal = $personalStatement->fetch();
            if ($personal) {
                $place = array_replace($place, $personal);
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
        $place['canEdit'] = $claims !== null;
        $place['lastVisitedAt'] = $lastVisitedAt;
        $place['markerColor'] = $this->markerColor($visitStatus);
        $place['images'] = $imagesStatement->fetchAll();
        foreach ($place['images'] as &$image) {
            $image['imageUrl'] = $this->imageUrl($image['imageUrl']);
        }
        unset($image);

        $this->respond(200, $place);
    }

    private function listCategories(): never
    {
        $statement = $this->db->query(
            "SELECT code, name FROM place_categories ORDER BY (code = 'inne'), name, code"
        );
        $this->respond(200, ['items' => $statement->fetchAll()]);
    }

    private function createPlace(array $body): never
    {
        $claims = $this->requireAuth();
        $data = $this->validatePlaceData($body);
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

        if ($visibility === 'public' && !$confirmDistinct) {
            $this->assertDistinctPublicPlace($data['name'], $data['latitude'], $data['longitude']);
        }

        $id = $this->uuid();
        $status = 'approved';
        $lastVisitedAt = null;
        $this->db->beginTransaction();
        try {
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
                $data['description'],
                $data['address'],
                $data['category'],
                $data['latitude'],
                $data['longitude'],
                $data['hasAccommodation'] ? 1 : 0,
                $data['hasFood'] ? 1 : 0,
                $visibility,
                $status,
            ]);
            if ($hasVisitSelection || $hasVisitStatus) {
                $selectedStatus = $hasVisitStatus ? $visitStatus : ($visited ? 'visited' : 'planned');
                $lastVisitedAt = $this->saveUserPlaceStatus($claims['sub'], $id, $selectedStatus);
            } else {
                $this->db->prepare("INSERT INTO user_places (user_id, place_id, status) VALUES (?, ?, 'planned')")
                    ->execute([$claims['sub'], $id]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        $response = ['id' => $id, 'status' => $status, 'visibility' => $visibility];
        if ($hasVisitSelection || $hasVisitStatus) {
            $response['visitStatus'] = $selectedStatus;
            $response['lastVisitedAt'] = $lastVisitedAt;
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

    private function editPlace(string $placeId, array $body): never
    {
        $claims = $this->requireAuth();
        $fields = ['name', 'category', 'latitude', 'longitude', 'description', 'address', 'hasAccommodation', 'hasFood'];
        $allowed = array_merge($fields, ['visibility', 'confirmDistinct', 'visited', 'visitStatus', 'applyToShared']);
        if ($body === [] || array_diff(array_keys($body), $allowed) !== []) {
            $this->invalidRequest(['place' => 'Podaj dozwolone pola do edycji.']);
        }
        $hasVisitSelection = array_key_exists('visited', $body);
        $visited = $body['visited'] ?? null;
        $hasVisitStatus = array_key_exists('visitStatus', $body);
        $visitStatus = $body['visitStatus'] ?? null;
        if (($body['visibility'] ?? 'public') !== 'public' ||
            !is_bool($body['confirmDistinct'] ?? false) ||
            ($body['applyToShared'] ?? false) !== false ||
            ($hasVisitSelection && !is_bool($visited)) ||
            ($hasVisitStatus && !in_array($visitStatus, ['planned', 'visited', 'avoid'], true)) ||
            ($hasVisitSelection && $hasVisitStatus)) {
            $this->invalidRequest(['place' => 'Niektóre pola mają niepoprawny format.']);
        }

        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                "SELECT p.owner_id, p.visibility, p.status, " . self::PERSONAL_FIELDS_SQL . "
                   FROM places p
                   LEFT JOIN place_personal_data pp ON pp.place_id = p.id AND pp.user_id = ?
                  WHERE p.id = ? FOR UPDATE"
            );
            $statement->execute([$claims['sub'], $placeId]);
            $place = $statement->fetch();
            if (!$place || ($place['owner_id'] !== $claims['sub'] &&
                !($place['visibility'] === 'public' && $place['status'] === 'approved'))) {
                throw new ApiException(404, ['error' => 'PLACE_NOT_FOUND']);
            }
            $changes = array_intersect_key($body, array_flip($fields));
            if ($hasVisitSelection) {
                $lastVisitedAt = $this->saveUserPlaceStatus($claims['sub'], $placeId, $visited ? 'visited' : 'planned');
            } elseif ($hasVisitStatus) {
                $current = $this->db->prepare(
                    'SELECT status FROM user_places WHERE user_id = ? AND place_id = ? FOR UPDATE'
                );
                $current->execute([$claims['sub'], $placeId]);
                $currentStatus = $current->fetch()['status'] ?? null;
                $recordVisit = in_array($visitStatus, ['visited', 'avoid'], true) &&
                    !in_array($currentStatus, ['visited', 'avoid'], true);
                $lastVisitedAt = $this->saveUserPlaceStatus($claims['sub'], $placeId, $visitStatus, $recordVisit);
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
                $this->db->prepare(
                    'INSERT INTO place_personal_data
                        (user_id, place_id, name, category, latitude, longitude, description, address, has_accommodation, has_food)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE name = VALUES(name), category = VALUES(category),
                         latitude = VALUES(latitude), longitude = VALUES(longitude),
                         description = VALUES(description), address = VALUES(address),
                         has_accommodation = VALUES(has_accommodation), has_food = VALUES(has_food)'
                )->execute([
                    $claims['sub'], $placeId, $data['name'], $data['category'],
                    $data['latitude'], $data['longitude'], $data['description'], $data['address'],
                    $data['hasAccommodation'] ? 1 : 0, $data['hasFood'] ? 1 : 0,
                ]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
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
        $this->respond(200, $response);
    }

    private function myPlaces(): never
    {
        $claims = $this->requireAuth();
        $status = $_GET['status'] ?? null;
        if ($status !== null && !in_array($status, ['planned', 'visited', 'avoid'], true)) {
            $this->invalidRequest(['status' => 'Dozwolone wartości to planned, visited lub avoid.']);
        }

        $sql = 'SELECT p.id, ' . self::PERSONAL_FIELDS_SQL . ',
                       up.status AS visitStatus, up.updated_at AS updatedAt,
                       ' . self::LAST_VISITED_SQL . ' AS lastVisitedAt,
                       ' . self::PERSONAL_IMAGE_SQL . ' AS thumbnailUrl
                  FROM user_places up
                  JOIN places p ON p.id = up.place_id
                  LEFT JOIN place_personal_data pp ON pp.user_id = up.user_id AND pp.place_id = p.id
                 WHERE up.user_id = ?';
        $parameters = [$claims['sub']];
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
            $item['markerColor'] = $this->markerColor($item['visitStatus']);
            $item['thumbnailUrl'] = $this->imageUrl($item['thumbnailUrl']);
        }
        unset($item);

        $this->respond(200, ['items' => $items]);
    }

    private function updateUserPlace(string $placeId, array $body): never
    {
        $claims = $this->requireAuth();
        $status = $body['status'] ?? null;
        if (!in_array($status, ['planned', 'visited', 'avoid'], true)) {
            $this->invalidRequest(['status' => 'Dozwolone wartości to planned, visited lub avoid.']);
        }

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
            $lastVisitedAt = $this->saveUserPlaceStatus($claims['sub'], $placeId, $status);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        $this->respond(200, ['placeId' => $placeId, 'status' => $status, 'lastVisitedAt' => $lastVisitedAt]);
    }

    private function saveUserPlaceStatus(string $userId, string $placeId, string $status, bool $recordVisit = true): ?string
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
                'INSERT INTO place_visits (id, user_id, place_id, visited_at) VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
            );
            $insert->execute([$this->uuid(), $userId, $placeId]);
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
        $this->requirePlaceAccessible($placeId, $claims['sub']);
        if ($contentType === 'multipart/form-data') {
            $this->uploadImage($placeId, $claims['sub'], $body, $scriptDirectory);
        }

        $this->invalidRequest(['image' => 'Prześlij zdjęcie jako multipart/form-data w polu image.']);
    }

    private function uploadImage(string $placeId, string $userId, array $body, string $scriptDirectory): never
    {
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
            $this->db->prepare("INSERT INTO user_places (user_id, place_id, status) VALUES (?, ?, 'planned')
                ON DUPLICATE KEY UPDATE user_id = user_id")->execute([$userId, $placeId]);
            $statement = $this->db->prepare(
                'INSERT INTO place_images (id, place_id, added_by, image_url, caption) VALUES (?, ?, ?, ?, ?)'
            );
            $statement->execute([$imageId, $placeId, $userId, 'local:' . $imageId, $caption]);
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
        $this->respond(201, [
            'id' => $imageId,
            'imageUrl' => $scriptDirectory . '/api/v1/images/' . $imageId,
        ]);
    }

    private function getUploadedImage(string $imageId): never
    {
        $claims = $this->requireAuth();
        $statement = $this->db->prepare(
            "SELECT i.id
               FROM place_images i JOIN places p ON p.id = i.place_id
              WHERE i.id = ? AND i.image_url = ? AND i.added_by = ?
              LIMIT 1"
        );
        $statement->execute([$imageId, 'local:' . $imageId, $claims['sub']]);
        if (!$statement->fetch()) {
            throw new ApiException(404, ['error' => 'IMAGE_NOT_FOUND']);
        }
        $path = $this->userImageDirectory($claims['sub']) . DIRECTORY_SEPARATOR . $imageId;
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

        $statement = $this->db->prepare(
            'INSERT INTO place_ratings (user_id, place_id, score) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE score = VALUES(score)'
        );
        $statement->execute([$claims['sub'], $placeId, $score]);
        $this->respond(200, ['placeId' => $placeId, 'score' => $score]);
    }

    private function reviewPlace(string $placeId, array $body): never
    {
        $claims = $this->requireAuth();
        if ($claims['role'] !== 'admin') {
            throw new ApiException(403, ['error' => 'ADMIN_REQUIRED']);
        }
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
        $name = strtr($name, ['ł' => 'l', 'Ł' => 'L']);
        $normalized = function_exists('iconv')
            ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)
            : false;
        if ($normalized === false) {
            $normalized = $name;
        }
        $normalized = strtolower($normalized);
        $normalized = preg_replace('/[^a-z0-9]+/', ' ', $normalized) ?? '';
        return trim($normalized);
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
