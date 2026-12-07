<?php
declare(strict_types=1);

// Use only the explicitly selected local test database; all writes are temporary.
$config = require __DIR__ . '/../docker/test-host/private-osm-test-config.php';
$db = $config['db'];
$pdo = new PDO(
    "mysql:host={$db['host']};dbname={$db['dbname']};charset={$db['charset']}",
    $db['user'], $db['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$pdo->exec('CREATE TEMPORARY TABLE osm_poi_action_test LIKE osm_poi');

// Exercise the actual sync upsert without running network collection or touching stored POIs.
$sql = null;
foreach (token_get_all(file_get_contents(__DIR__ . '/../public/sync.php')) as $token) {
    if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING
        && str_starts_with($token[1], "'INSERT INTO osm_poi ")) {
        $sql = str_replace(["\\'", "\\\\"], ["'", "\\"], substr($token[1], 1, -1));
        break;
    }
}
if ($sql === null) {
    throw new RuntimeException('Sync upsert not found');
}
$upsert = $pdo->prepare(str_replace('INSERT INTO osm_poi ', 'INSERT INTO osm_poi_action_test ', $sql));
$checks = 0;
foreach (['node', 'way', 'relation'] as $type) {
    foreach ([
        // Same Japanese date, including when UTC crosses midnight.
        ['2026-10-24 01:00:00', '2026-10-24 10:00:00', 'create'],
        ['2026-10-23 23:59:00', '2026-10-24 00:01:00', 'create'],
        ['2026-10-24 14:58:00', '2026-10-24 14:59:59', 'create'],
        // Japanese midnight, even when both timestamps have the same UTC date.
        ['2026-10-24 14:59:59', '2026-10-24 15:00:00', 'modify'],
        ['2026-10-24 01:00:00', '2026-10-25 01:00:00', 'modify'],
        // Existing objects with no known creation timestamp must stay modified.
        [null, '2026-10-24 10:00:00', 'modify'],
    ] as [$created, $edited, $expected]) {
        $pdo->exec('DELETE FROM osm_poi_action_test');
        $save = static function (string $date, string $action, ?string $creation, int $uid) use ($upsert, $type): void {
            $upsert->execute([
                $type, 1, 'Test', 'amenity', 'bench', 35, 135, null,
                null, null, null, null, null, null, '{}', $date, $uid, $uid,
                "Editor {$uid}", $action, $creation, $creation === null ? null : $uid,
                $creation === null ? null : "Editor {$uid}",
            ]);
        };
        $save($created ?? $edited, $created === null ? 'modify' : 'create', $created, 100);
        $save($edited, 'modify', null, 200);
        // A second follow-up must retain the original creation metadata too.
        $save($edited, 'modify', null, 200);
        $row = $pdo->query('SELECT * FROM osm_poi_action_test')->fetch(PDO::FETCH_ASSOC);
        if ($row['change_action'] !== $expected || $row['created_osm_at'] !== $created
            || $row['osm_timestamp'] !== $edited || (int) $row['editor_uid'] !== 200
            || ($created !== null && ((int) $row['creator_uid'] !== 100 || $row['creator_name'] !== 'Editor 100'))) {
            throw new RuntimeException(json_encode([$type, $created, $edited, $expected, $row]));
        }
        if ($created !== null) {
            $save('2026-10-26 01:00:00', 'modify', null, 200);
            if ($pdo->query('SELECT change_action FROM osm_poi_action_test')->fetchColumn() !== 'modify') {
                throw new RuntimeException('Later-day edits must become modify');
            }
        }
        $checks++;
    }
}
echo "Change action: {$checks} cases passed\n";
