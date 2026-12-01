<?php
declare(strict_types=1);

final class PushSubscriptionRepository
{
    public static function upsert(int $farmId, int $userId, array $subscription): int
    {
        $endpoint = trim((string)($subscription['endpoint'] ?? ''));
        $keys = $subscription['keys'] ?? [];
        $p256dh = is_array($keys) ? trim((string)($keys['p256dh'] ?? '')) : '';
        $auth = is_array($keys) ? trim((string)($keys['auth'] ?? '')) : '';
        if ($endpoint === '' || strlen($endpoint) > 2048 || $p256dh === '' || $auth === '') {
            throw new InvalidArgumentException('Некорректная Push-подписка.');
        }

        PushEndpoint::resolve($endpoint);
        self::validateBase64Url($p256dh, 65, true);
        self::validateBase64Url($auth, 16, false);
        if ((string)($subscription['encoding'] ?? 'aes128gcm') !== 'aes128gcm') {
            throw new InvalidArgumentException('Only aes128gcm is supported.');
        }

        $endpointHash = hash('sha256', $endpoint);
        $encoding = (string)($subscription['encoding'] ?? 'aes128gcm');
        $userAgent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
        Db::run(
            'INSERT INTO push_subscriptions
                (farm_id, user_id, endpoint, endpoint_hash, p256dh_key, auth_key, content_encoding, user_agent, revoked_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE
                p256dh_key = VALUES(p256dh_key), auth_key = VALUES(auth_key),
                content_encoding = VALUES(content_encoding), user_agent = VALUES(user_agent),
                revoked_at = NULL, updated_at = CURRENT_TIMESTAMP',
            [$farmId, $userId, $endpoint, $endpointHash, $p256dh, $auth, $encoding, $userAgent]
        );
        $row = Db::one(
            'SELECT id FROM push_subscriptions WHERE farm_id = ? AND user_id = ? AND endpoint_hash = ? LIMIT 1',
            [$farmId, $userId, $endpointHash]
        );
        if ($row === null) {
            throw new RuntimeException('Push subscription was not saved.');
        }
        return (int)$row['id'];
    }

    public static function activeForUser(int $farmId, int $userId): array
    {
        return Db::all(
            'SELECT id, endpoint, p256dh_key, auth_key, content_encoding
               FROM push_subscriptions
              WHERE farm_id = ? AND user_id = ? AND revoked_at IS NULL
              ORDER BY id',
            [$farmId, $userId]
        );
    }

    public static function revoke(int $farmId, int $userId, ?string $endpoint = null): int
    {
        $sql = 'UPDATE push_subscriptions SET revoked_at = CURRENT_TIMESTAMP
                 WHERE farm_id = ? AND user_id = ? AND revoked_at IS NULL';
        $params = [$farmId, $userId];
        if ($endpoint !== null && $endpoint !== '') {
            $sql .= ' AND endpoint_hash = ?';
            $params[] = hash('sha256', $endpoint);
        }
        return Db::run($sql, $params)->rowCount();
    }

    public static function markSent(int $farmId, int $userId, int $id): void
    {
        Db::run(
            'UPDATE push_subscriptions
                SET last_success_at = CURRENT_TIMESTAMP, failure_count = 0
              WHERE id = ? AND farm_id = ? AND user_id = ?',
            [$id, $farmId, $userId]
        );
    }

    public static function markFailed(int $farmId, int $userId, int $id, bool $permanent): void
    {
        Db::run(
            'UPDATE push_subscriptions
                SET failure_count = failure_count + 1,
                    last_failure_at = CURRENT_TIMESTAMP,
                    revoked_at = CASE WHEN ? = 1 THEN CURRENT_TIMESTAMP ELSE revoked_at END
              WHERE id = ? AND farm_id = ? AND user_id = ?',
            [$permanent ? 1 : 0, $id, $farmId, $userId]
        );
    }

    private static function validateBase64Url(string $value, int $length, bool $uncompressed): void
    {
        if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value) || strlen($value) % 4 === 1) {
            throw new InvalidArgumentException('Invalid push subscription key.');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false || !hash_equals($value, rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=')) || strlen($decoded) !== $length || ($uncompressed && $decoded[0] !== "\x04")) {
            throw new InvalidArgumentException('Invalid push subscription key.');
        }
        if ($uncompressed) {
            $der = hex2bin('3059301306072A8648CE3D020106082A8648CE3D030107034200') . $decoded;
            $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
            if (openssl_pkey_get_public($pem) === false) {
                throw new InvalidArgumentException('p256dh is not a valid P-256 point.');
            }
        }
    }
}
