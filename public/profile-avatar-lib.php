<?php
declare(strict_types=1);

/** Returns a map of returned OSM user IDs to image URLs, or null if the request failed. */
function fetchProfileAvatarUrls(array $config, array $uids, int $timeout): ?array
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

    $urls = [];
    foreach ($payload['users'] as $entry) {
        $user = $entry['user'] ?? [];
        $uid = (string) ($user['id'] ?? '');
        if ($uid === '') {
            continue;
        }
        $avatarUrl = trim((string) ($user['img']['href'] ?? ''));
        if ($avatarUrl === '') {
            $urls[$uid] = null;
        } elseif (strlen($avatarUrl) <= 2048
            && filter_var($avatarUrl, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($avatarUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
        ) {
            $urls[$uid] = $avatarUrl;
        }
    }
    return $urls;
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
        $urls = fetchProfileAvatarUrls($config, [$uid], 2);
        if ($urls === null || !array_key_exists($uid, $urls)) {
            return $cachedUrl;
        }

        prepareProfileAvatarUpsert($pdo)->execute([$uid, $urls[$uid], $requestedAt]);
        $cache->execute([$uid]);
        return $cache->fetch()['avatar_url'] ?? null;
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}
