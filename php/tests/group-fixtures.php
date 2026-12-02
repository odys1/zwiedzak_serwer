<?php
declare(strict_types=1);

function createTestGroup(PDO $db, string $userId): string
{
    $id = $db->query('SELECT UUID()')->fetchColumn();
    $db->prepare('INSERT INTO travel_groups (id, owner_id, name) VALUES (?, ?, ?)')
        ->execute([$id, $userId, 'Test group ' . $id]);
    $db->prepare('INSERT INTO group_members (group_id, user_id) VALUES (?, ?)')
        ->execute([$id, $userId]);
    return $id;
}

function deleteTestGroup(PDO $db, ?string $groupId): void
{
    if ($groupId !== null) {
        $db->prepare('DELETE FROM travel_groups WHERE id = ?')->execute([$groupId]);
    }
}
