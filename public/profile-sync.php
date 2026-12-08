<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('OSM_PROFILE_SYNC_ADMIN')) {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/profile-lib.php';
require_once __DIR__ . '/profile-avatar-lib.php';
$config = require __DIR__ . '/bootstrap.php';
$db = $config['db'];
$pdo = new PDO(
    "mysql:host={$db['host']};dbname={$db['dbname']};charset={$db['charset']}",
    $db['user'],
    $db['pass'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
if ((int) $pdo->query("SELECT GET_LOCK('osm_profile_sync', 0)")->fetchColumn() !== 1) {
    throw new RuntimeException('Profile aggregation is already running.');
}

$utc = new DateTimeZone('UTC');
$jst = new DateTimeZone('Asia/Tokyo');
$nowUtc = new DateTimeImmutable('now', $utc);
$nowJst = $nowUtc->setTimezone($jst);
$periodStart = $nowUtc->modify('-365 days')->format('Y-m-d H:i:s');
$periodEnd = $nowUtc->format('Y-m-d H:i:s');
$currentMonth = $nowJst->modify('first day of this month')->setTime(0, 0);
$monthStartUtc = $currentMonth->modify('-12 months')->setTimezone($utc)->format('Y-m-d H:i:s');
$calculatedAt = $periodEnd;

$fetchAll = static function (PDO $pdo, string $sql, array $parameters = []): array {
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    return $statement->fetchAll();
};

$baseRows = $fetchAll($pdo,
    "SELECT editor_uid,
            MAX(COALESCE(NULLIF(editor_name,''),'不明')) AS editor_name,
            COUNT(*) AS total_count,
            SUM(change_action = 'create') AS create_count,
            SUM(change_action = 'modify') AS modify_count,
            COUNT(DISTINCT changeset_id) AS changeset_count,
            COUNT(DISTINCT DATE(DATE_ADD(osm_timestamp, INTERVAL 9 HOUR))) AS active_day_count,
            COUNT(DISTINCT NULLIF(prefecture,'')) AS prefecture_count,
            COUNT(DISTINCT category) AS category_count,
            MIN(osm_timestamp) AS first_activity_at,
            MAX(osm_timestamp) AS last_activity_at
       FROM osm_poi
      WHERE editor_uid IS NOT NULL
        AND osm_timestamp >= :period_start AND osm_timestamp < :period_end
      GROUP BY editor_uid",
    ['period_start' => $periodStart, 'period_end' => $periodEnd]
);

$profileCacheRows = $fetchAll(
    $pdo,
    'SELECT editor_uid, osm_display_name, name_checked_at, checked_at FROM mapper_profile_avatars'
);
$profileCache = array_column($profileCacheRows, null, 'editor_uid');
$profileRefreshBefore = $nowUtc->modify('-30 days')->format('Y-m-d H:i:s');
$profileCandidates = [];
foreach ($baseRows as $row) {
    $uid = (string) $row['editor_uid'];
    // Reserved high UIDs belong to the local synthetic data set.
    if ((int) $uid >= 6000000000000000) continue;
    $cached = $profileCache[$uid] ?? [];
    $checkedAt = min($cached['name_checked_at'] ?? '', $cached['checked_at'] ?? '');
    if ($checkedAt < $profileRefreshBefore) {
        $profileCandidates[] = ['uid' => $uid, 'checkedAt' => $checkedAt];
    }
}
usort($profileCandidates, static function (array $left, array $right): int {
    $checkedOrder = strcmp($left['checkedAt'], $right['checkedAt']);
    return $checkedOrder !== 0 ? $checkedOrder : strnatcmp($left['uid'], $right['uid']);
});
$profileRefreshLimit = max(0, min(1000, (int) ($config['profile_avatar_refresh_limit'] ?? 200)));
$profileUids = array_column(array_slice($profileCandidates, 0, $profileRefreshLimit), 'uid');

$profileUpdates = [];
foreach (array_chunk($profileUids, 100) as $uidChunk) {
    $profiles = fetchOsmPublicProfiles($config, $uidChunk, 15);
    if ($profiles === null) {
        fwrite(STDERR, "Public profile refresh skipped: OSM user API request failed.\n");
        continue;
    }
    foreach ($uidChunk as $uid) {
        if (isset($profiles[$uid])) $profileUpdates[$uid] = $profiles[$uid];
    }
}

$monthRows = $fetchAll($pdo,
    "SELECT editor_uid,
            DATE_FORMAT(DATE_ADD(osm_timestamp, INTERVAL 9 HOUR), '%Y-%m-01') AS period_start,
            COUNT(*) AS total_count,
            SUM(change_action = 'create') AS create_count,
            SUM(change_action = 'modify') AS modify_count,
            COUNT(DISTINCT DATE(DATE_ADD(osm_timestamp, INTERVAL 9 HOUR))) AS active_day_count,
            MIN(osm_timestamp) AS first_activity_at,
            MAX(osm_timestamp) AS last_activity_at
       FROM osm_poi
      WHERE editor_uid IS NOT NULL AND osm_timestamp >= :period_start
      GROUP BY editor_uid, period_start
      ORDER BY editor_uid, period_start",
    ['period_start' => $monthStartUtc]
);

$categories = $fetchAll($pdo,
    "SELECT editor_uid, category, COALESCE(category_value,'') AS category_value,
            COUNT(*) AS total_count,
            SUM(change_action = 'create') AS create_count,
            SUM(change_action = 'modify') AS modify_count
       FROM osm_poi
      WHERE editor_uid IS NOT NULL
        AND osm_timestamp >= :period_start AND osm_timestamp < :period_end
      GROUP BY editor_uid, category, COALESCE(category_value,'')",
    ['period_start' => $periodStart, 'period_end' => $periodEnd]
);

$prefectures = $fetchAll($pdo,
    "SELECT editor_uid, COALESCE(NULLIF(prefecture,''),'日本国外・判定不能') AS prefecture,
            COUNT(*) AS total_count,
            SUM(change_action = 'create') AS create_count,
            SUM(change_action = 'modify') AS modify_count,
            COUNT(DISTINCT DATE(DATE_ADD(osm_timestamp, INTERVAL 9 HOUR))) AS active_day_count
       FROM osm_poi
      WHERE editor_uid IS NOT NULL
        AND osm_timestamp >= :period_start AND osm_timestamp < :period_end
      GROUP BY editor_uid, COALESCE(NULLIF(prefecture,''),'日本国外・判定不能')",
    ['period_start' => $periodStart, 'period_end' => $periodEnd]
);
$prefecturesByUid = [];
$prefectureValuesByUid = [];
$prefectureActiveDayValuesByUid = [];
foreach ($prefectures as $row) {
    $prefecturesByUid[(string) $row['editor_uid']][] = (string) $row['prefecture'];
    $prefectureValuesByUid[(string) $row['editor_uid']][(string) $row['prefecture']] = (int) $row['total_count'];
    $prefectureActiveDayValuesByUid[(string) $row['editor_uid']][(string) $row['prefecture']] = (int) $row['active_day_count'];
}
$categoryValuesByUid = [];
foreach ($categories as $row) {
    $categoryValuesByUid[(string) $row['editor_uid']][(string) $row['category'] . '=' . (string) $row['category_value']] = (int) $row['total_count'];
}

$backfill = $pdo->query(
    "SELECT COUNT(*) = 0 FROM osm_sync_state WHERE state_key = 'profile_badges_initialized'"
)->fetchColumn();
$backfill = (int) $backfill === 1;

$pdo->beginTransaction();
try {
    foreach (['mapper_profile_categories', 'mapper_profile_prefectures', 'mapper_activity_weeks', 'mapper_activity_months', 'mapper_profile_stats'] as $table) {
        $pdo->exec("DELETE FROM {$table}");
    }

    $insertMonth = $pdo->prepare(
        'INSERT INTO mapper_activity_months VALUES (?,?,?,?,?,?,?,?,?)'
    );
    foreach ($monthRows as $row) {
        $insertMonth->execute([
            $row['editor_uid'], $row['period_start'], $row['total_count'],
            $row['create_count'], $row['modify_count'], $row['active_day_count'],
            $row['first_activity_at'], $row['last_activity_at'], $calculatedAt,
        ]);
    }

    $insertCategory = $pdo->prepare(
        'INSERT INTO mapper_profile_categories VALUES (?,?,?,?,?,?,?)'
    );
    foreach ($categories as $row) {
        $insertCategory->execute([
            $row['editor_uid'], $row['category'], $row['category_value'],
            $row['total_count'], $row['create_count'], $row['modify_count'], $calculatedAt,
        ]);
    }

    $insertPrefecture = $pdo->prepare(
        'INSERT INTO mapper_profile_prefectures
         (editor_uid,prefecture,total_count,create_count,modify_count,active_day_count,calculated_at)
         VALUES (?,?,?,?,?,?,?)'
    );
    foreach ($prefectures as $row) {
        $insertPrefecture->execute([
            $row['editor_uid'], $row['prefecture'], $row['total_count'],
            $row['create_count'], $row['modify_count'], $row['active_day_count'], $calculatedAt,
        ]);
    }

    $insertStats = $pdo->prepare(
        'INSERT INTO mapper_profile_stats VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $upsertAvatar = prepareProfileAvatarUpsert($pdo);
    $updateName = $pdo->prepare(
        'INSERT INTO mapper_profile_avatars (editor_uid, checked_at, osm_display_name, name_checked_at)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE osm_display_name = VALUES(osm_display_name),
                                 name_checked_at = VALUES(name_checked_at)'
    );
    foreach ($profileUpdates as $uid => $profile) {
        if (array_key_exists('avatar_url', $profile)) {
            $upsertAvatar->execute([$uid, $profile['avatar_url'], $calculatedAt]);
        }
        if (isset($profile['display_name'])) {
            $updateName->execute([$uid, '1970-01-01 00:00:00', $profile['display_name'], $calculatedAt]);
        }
    }
    $badgeSelect = $pdo->prepare(
        'SELECT progress_value, badge_version, revoked_at
           FROM mapper_badges WHERE editor_uid = ? AND badge_key = ?'
    );
    $badgeInsert = $pdo->prepare(
        'INSERT INTO mapper_badges
         (editor_uid,badge_key,earned_at,progress_updated_at,progress_value,badge_version,acquisition_source)
         VALUES (?,?,?,?,?,?,?)'
    );
    $badgeUpdate = $pdo->prepare(
        'UPDATE mapper_badges
            SET progress_value = ?, progress_updated_at = ?, badge_version = ?,
                revoked_at = NULL, revoked_reason = NULL
          WHERE editor_uid = ? AND badge_key = ?'
    );
    $badgeRevoke = $pdo->prepare(
        'UPDATE mapper_badges
            SET progress_value = ?, progress_updated_at = ?, badge_version = ?,
                revoked_at = ?, revoked_reason = ?
          WHERE editor_uid = ? AND badge_key = ?'
    );

    foreach ($baseRows as $stats) {
        $uid = (string) $stats['editor_uid'];
        $name = $profileUpdates[$uid]['display_name'] ?? $profileCache[$uid]['osm_display_name'] ?? $stats['editor_name'];
        $stats = array_map(static fn($value) => is_numeric($value) ? (int) $value : $value, $stats);
        $stats['prefectures'] = $prefecturesByUid[$uid] ?? [];
        $stats['prefecture_values'] = $prefectureValuesByUid[$uid] ?? [];
        $stats['prefecture_active_day_values'] = $prefectureActiveDayValuesByUid[$uid] ?? [];
        $stats['category_values'] = $categoryValuesByUid[$uid] ?? [];
        $insertStats->execute([
            $uid, $name, $periodStart, $periodEnd,
            $stats['total_count'], $stats['create_count'], $stats['modify_count'],
            $stats['changeset_count'], $stats['active_day_count'], 0, 0,
            $stats['prefecture_count'], $stats['category_count'],
            0, 0,
            0, 0,
            $stats['first_activity_at'], $stats['last_activity_at'], $calculatedAt,
        ]);

        foreach (profileBadgeDefinitions() as $key => $definition) {
            $progress = profileBadgeProgress($stats, $definition);
            $version = (int) ($definition['version'] ?? 1);
            $badgeSelect->execute([$uid, $key]);
            $existing = $badgeSelect->fetch();
            if ($progress < $definition['threshold']) {
                if ($existing !== false && (int) $existing['badge_version'] < $version && $existing['revoked_at'] === null) {
                    $badgeRevoke->execute([
                        $progress, $calculatedAt, $version, $calculatedAt,
                        '獲得条件の変更', $uid, $key,
                    ]);
                }
            } elseif ($existing === false) {
                $badgeInsert->execute([
                    $uid, $key, $calculatedAt, $calculatedAt, $progress,
                    $version,
                    $backfill ? 'backfill' : 'live',
                ]);
            } elseif ($progress > (int) $existing['progress_value']
                || (int) $existing['badge_version'] < $version
                || $existing['revoked_at'] !== null) {
                $badgeUpdate->execute([$progress, $calculatedAt, $version, $uid, $key]);
            }
        }
    }

    $state = $pdo->prepare(
        "INSERT INTO osm_sync_state (state_key,state_value) VALUES ('profile_badges_initialized',?)
         ON DUPLICATE KEY UPDATE state_value=VALUES(state_value)"
    );
    $state->execute([$calculatedAt]);
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    throw $e;
}

printf(
    "Profile aggregation completed: %d mappers, %d months, %d categories, %d prefectures, %d public profile checks.\n",
    count($baseRows), count($monthRows), count($categories), count($prefectures), count($profileUids)
);
$pdo->query("SELECT RELEASE_LOCK('osm_profile_sync')");
