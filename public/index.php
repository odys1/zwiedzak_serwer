<?php
declare(strict_types=1);

$appRoot = getenv('ZWIEDZAK_APP_ROOT') ?: dirname(__DIR__);
if (!is_file($appRoot . '/php/src/Config.php')) {
    $siblingAppRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . basename(__DIR__);
    if (is_file($siblingAppRoot . '/php/src/Config.php')) {
        $appRoot = $siblingAppRoot;
    }
}

require_once $appRoot . '/php/src/Config.php';
require_once $appRoot . '/php/src/Database.php';
require_once $appRoot . '/php/src/Jwt.php';
require_once $appRoot . '/vendor/autoload.php';
require_once $appRoot . '/php/src/RegistrationCodes.php';
require_once $appRoot . '/php/src/RegistrationMailer.php';
require_once $appRoot . '/php/src/Api.php';

try {
    $config = Config::load();
    $database = Database::connect($config);
    (new Api($database, $config['jwt_secret'], new RegistrationMailer($config['mail'])))->handle();
} catch (Throwable $error) {
    error_log(sprintf(
        'Zwiedzak API bootstrap error: %s in %s:%d',
        $error->getMessage(),
        $error->getFile(),
        $error->getLine()
    ));
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'INTERNAL_SERVER_ERROR']);
}
