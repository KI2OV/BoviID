<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
Auth::requireLoginJson();

$user = Auth::user();
$farmId = (int)$user['farm_id'];
$userId = (int)$user['id'];
$action = (string)($_GET['action'] ?? 'status');

function push_request_body(int $maxBytes = 65536): array
{
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > $maxBytes) {
        json_err('Слишком большой запрос.', 413);
    }
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || strlen($raw) > $maxBytes) {
        json_err('Слишком большой запрос.', 413);
    }
    $body = json_decode($raw ?: '{}', true);
    return is_array($body) ? $body : [];
}

try {
    if ($action === 'status' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        json_ok([
            'public_key' => (string)cfg('push.vapid_public_key', ''),
            'count' => count(PushSubscriptionRepository::activeForUser($farmId, $userId)),
        ]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_err('Метод не поддерживается.', 405);
    }
    csrf_guard();
    $body = push_request_body();
    if ($action === 'subscribe') {
        $id = PushSubscriptionRepository::upsert($farmId, $userId, $body);
        Audit::log('push_subscription', $id, 'subscribe', ['user_id' => $userId]);
        json_ok(['id' => $id]);
    }
    if ($action === 'unsubscribe') {
        $endpoint = isset($body['endpoint']) ? (string)$body['endpoint'] : null;
        $count = PushSubscriptionRepository::revoke($farmId, $userId, $endpoint);
        Audit::log('push_subscription', null, 'unsubscribe', ['count' => $count, 'user_id' => $userId]);
        json_ok(['count' => $count]);
    }
    if ($action === 'test') {
        $now = time();
        $last = (int)($_SESSION['push_last_test_at'] ?? 0);
        if ($last > 0 && $now - $last < 30) {
            json_err('Повторная тестовая отправка временно ограничена.', 429, ['retry_after' => 30 - ($now - $last)]);
        }
        $_SESSION['push_last_test_at'] = $now;
        $sender = new WebPushSender();
        $sent = 0;
        $failed = 0;
        $retryAfter = null;
        foreach (PushSubscriptionRepository::activeForUser($farmId, $userId) as $subscription) {
            try {
                $sender->send($subscription, [
                    'title' => 'BoviID',
                    'body' => 'Тестовое уведомление получено.',
                    'url' => 'pages/today.php',
                ]);
                PushSubscriptionRepository::markSent($farmId, $userId, (int)$subscription['id']);
                Audit::log('push_subscription', (int)$subscription['id'], 'delivered', ['user_id' => $userId]);
                $sent++;
            } catch (Throwable $e) {
                $status = $e instanceof PushDeliveryException ? $e->status() : 0;
                $retry = $e instanceof PushDeliveryException ? $e->retryAfter() : null;
                if ($retry !== null) {
                    $retryAfter = $retryAfter === null ? $retry : max($retryAfter, $retry);
                }
                PushSubscriptionRepository::markFailed($farmId, $userId, (int)$subscription['id'], in_array($status, [404, 410], true));
                Audit::log('push_subscription', (int)$subscription['id'], 'delivery_failed', ['status' => $status, 'retry_after' => $retry]);
                error_log('Push test failed: ' . $e->getMessage());
                $failed++;
            }
        }
        Audit::log('push', null, 'test', ['sent' => $sent]);
        json_ok(['sent' => $sent, 'failed' => $failed, 'retry_after' => $retryAfter]);
    }
    json_err('Неизвестное действие.', 404);
} catch (InvalidArgumentException $e) {
    json_err($e->getMessage(), 400);
} catch (Throwable $e) {
    error_log('Push error: ' . $e->getMessage());
    json_err(cfg('debug') ? $e->getMessage() : 'Ошибка Push-уведомлений.', 500);
}
