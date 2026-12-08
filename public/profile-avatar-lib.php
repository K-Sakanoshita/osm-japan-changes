<?php
declare(strict_types=1);

/** Returns valid public OSM profiles keyed by user ID, or null if the request failed. */
function fetchOsmPublicProfiles(array $config, array $uids, int $timeout): ?array
{
    $osmApi = rtrim((string) ($config['osm_api'] ?? 'https://api.openstreetmap.org/api/0.6'), '/');
    $userAgent = trim((string) ($config['osm_user_agent'] ?? 'osm-japan-changes/1.0'));
    $context = stream_context_create([
        'http' => [
            'header' => "Accept: application/json\r\nUser-Agent: {$userAgent}\r\n",
            'timeout' => $timeout,
        ],
    ]);
    $url = $osmApi . '/users.json?users=' . rawurlencode(implode(',', $uids));
    $source = @file_get_contents($url, false, $context);
    $payload = $source === false ? null : json_decode($source, true);
    if (!is_array($payload['users'] ?? null)) {
        return null;
    }

    $profiles = [];
    foreach ($payload['users'] as $entry) {
        $user = $entry['user'] ?? [];
        $uid = (string) ($user['id'] ?? '');
        if ($uid === '') {
            continue;
        }
        $name = $user['display_name'] ?? null;
        $avatarUrl = trim((string) ($user['img']['href'] ?? ''));
        $profile = [];
        if (is_string($name) && trim($name) !== '' && mb_strlen($name, 'UTF-8') <= 255) {
            $profile['display_name'] = $name;
        }
        if ($avatarUrl === '') {
            $profile['avatar_url'] = null;
        } elseif (strlen($avatarUrl) <= 2048
            && filter_var($avatarUrl, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($avatarUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
        ) {
            $profile['avatar_url'] = $avatarUrl;
        }
        $profiles[$uid] = $profile;
    }
    return $profiles;
}

function prepareProfileAvatarUpsert(PDO $pdo): PDOStatement
{
    return $pdo->prepare(
        'INSERT INTO mapper_profile_avatars (editor_uid, avatar_url, checked_at)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE
            avatar_url = IF(VALUES(checked_at) >= checked_at, VALUES(avatar_url), avatar_url),
            checked_at = GREATEST(VALUES(checked_at), checked_at)'
    );
}

function refreshProfileAvatarOnView(
    PDO $pdo,
    array $config,
    string $uid,
    ?string $cachedUrl,
    ?string $checkedAt
): ?string {
    // Synthetic test accounts have no public OSM profile.
    $refreshBefore = gmdate('Y-m-d H:i:s', time() - 86400);
    if ((int) $uid >= 6000000000000000 || ($checkedAt !== null && $checkedAt >= $refreshBefore)) {
        return $cachedUrl;
    }

    $lockName = 'osm_profile_avatar_' . $uid;
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        return $cachedUrl;
    }

    try {
        $cache = $pdo->prepare('SELECT avatar_url, checked_at FROM mapper_profile_avatars WHERE editor_uid = ?');
        $cache->execute([$uid]);
        $latest = $cache->fetch();
        if ($latest && $latest['checked_at'] >= $refreshBefore) {
            return $latest['avatar_url'];
        }

        $requestedAt = gmdate('Y-m-d H:i:s');
        $profiles = fetchOsmPublicProfiles($config, [$uid], 2);
        $profile = $profiles[$uid] ?? [];
        if (!array_key_exists('avatar_url', $profile)) {
            return $cachedUrl;
        }

        prepareProfileAvatarUpsert($pdo)->execute([$uid, $profile['avatar_url'], $requestedAt]);
        $cache->execute([$uid]);
        return $cache->fetch()['avatar_url'] ?? null;
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}
