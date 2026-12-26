<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Database.php';
require_once dirname(__DIR__) . '/src/PlaceName.php';

$db = Database::connect(Config::load());
$db->beginTransaction();
try {
    $places = $db->query(
        "SELECT id, name, normalized_name FROM places WHERE source_name = 'Miejsca' FOR UPDATE"
    )->fetchAll();
    if ($places === []) {
        throw new RuntimeException('Nie znaleziono miejsc zaimportowanych z bazy Miejsca.');
    }
    $update = $db->prepare('UPDATE places SET normalized_name = ? WHERE id = ?');
    $changed = 0;
    foreach ($places as $place) {
        $normalized = PlaceName::normalize($place['name']);
        if ($normalized !== $place['normalized_name']) {
            $update->execute([$normalized, $place['id']]);
            $changed++;
        }
    }
    $db->commit();
    echo "Sprawdzono " . count($places) . " miejsc, poprawiono {$changed} nazw.\n";
} catch (Throwable $error) {
    $db->rollBack();
    throw $error;
}
