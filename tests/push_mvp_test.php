<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$opensslConfig = getenv('OPENSSL_CONF');
if ($opensslConfig === false || $opensslConfig === '') {
    foreach ([dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', dirname(PHP_BINARY) . '/../extras/ssl/openssl.cnf'] as $candidate) {
        if (is_file($candidate)) {
            putenv('OPENSSL_CONF=' . $candidate);
            $opensslConfig = $candidate;
            break;
        }
    }
}
if ($opensslConfig === false || $opensslConfig === '') {
    fwrite(STDERR, "INCONCLUSIVE: OpenSSL configuration file was not found.\n");
    exit(2);
}
$required = [
    'api/push.php',
    'src/PushSubscriptionRepository.php',
    'src/PushEndpoint.php',
    'src/WebPushSender.php',
    'assets/js/push.js',
    'sw.js',
    'db/Migration 002 push subscriptions.sql',
];
foreach ($required as $file) {
    if (!is_file($root . '/' . $file)) {
        fwrite(STDERR, "Missing $file\n");
        exit(1);
    }
}
$migration = file_get_contents($root . '/db/Migration 002 push subscriptions.sql');
foreach (['farm_id', 'user_id', 'endpoint_hash', 'p256dh_key', 'auth_key'] as $column) {
    if (!is_string($migration) || !str_contains($migration, $column)) {
        fwrite(STDERR, "Migration missing $column\n");
        exit(1);
    }
}
if (!is_string($migration) || !str_contains($migration, 'UNIQUE KEY uq_push_user_endpoint (farm_id, user_id, endpoint_hash)')) {
    fwrite(STDERR, "Migration unique endpoint index check failed\n");
    exit(1);
}
$apiSource = file_get_contents($root . '/api/push.php');
foreach (['$e->retryAfter()', 'in_array($status, [404, 410], true)', "['sent' => \$sent, 'failed' => \$failed, 'retry_after' => \$retryAfter]"] as $marker) {
    if (!is_string($apiSource) || !str_contains($apiSource, $marker)) {
        fwrite(STDERR, "API delivery handling check failed: $marker\n");
        exit(1);
    }
}
$repositorySource = file_get_contents($root . '/src/PushSubscriptionRepository.php');
if (!is_string($repositorySource) || substr_count($repositorySource, 'WHERE id = ? AND farm_id = ? AND user_id = ?') !== 2) {
    fwrite(STDERR, "Repository user isolation check failed\n");
    exit(1);
}
$pushJsSource = file_get_contents($root . '/assets/js/push.js');
foreach ([
    'subscription.unsubscribe()',
    'Частичный сбой:',
    'Повторите синхронизацию.',
    "bovi.push.pending-unsubscribe",
    'localStorage.setItem(pendingUnsubscribeKey',
    "typeof pending.serverRevoked !== 'boolean'",
    'serverRevoked ? Promise.resolve() : request',
    'if (subscription && subscription.endpoint !== pending.endpoint)',
    'setPendingUnsubscribe(subscription.endpoint, false)',
    'setPendingUnsubscribe(subscription.endpoint, true)',
    'Ошибка синхронизации:',
    'function unsubscribePendingSubscription(subscription)',
    'Браузерная подписка осталась:',
    'Отписка выполнена, но не удалось завершить синхронизацию состояния.',
    "error.message.indexOf('Отписка выполнена') === 0",
    'retryPendingUnsubscribe(pending)',
    "return request('unsubscribe'",
] as $marker) {
    if (!is_string($pushJsSource) || !str_contains($pushJsSource, $marker)) {
        fwrite(STDERR, "Push unsubscribe handling check failed: $marker\n");
        exit(1);
    }
}
echo "Push MVP static checks passed.\n";

$testConfig = [];
function cfg(string $key, $default = null)
{
    global $testConfig;
    return $testConfig[$key] ?? $default;
}
require $root . '/src/WebPushSender.php';
require $root . '/src/PushEndpoint.php';
$ipv4Endpoint = PushEndpoint::resolve('https://1.1.1.1/push');
if ($ipv4Endpoint['resolve'] !== ['1.1.1.1:443:1.1.1.1']) {
    fwrite(STDERR, "IPv4 CURLOPT_RESOLVE formatting test failed\n");
    exit(1);
}
try {
    PushEndpoint::resolve('https://203.0.113.10/push');
    fwrite(STDERR, "TEST-NET-3 rejection test failed\n");
    exit(1);
} catch (InvalidArgumentException $e) {
}
$ipv6Endpoint = PushEndpoint::resolve('https://[2001:4860:4860::8888]/push');
if ($ipv6Endpoint['resolve'] !== ['[2001:4860:4860::8888]:443:[2001:4860:4860::8888]']) {
    fwrite(STDERR, "IPv6 CURLOPT_RESOLVE formatting test failed\n");
    exit(1);
}
echo "IPv4/IPv6 endpoint tests passed.\n";
$sender = new WebPushSender();
$reflection = new ReflectionClass($sender);
$decodeKeyMethod = $reflection->getMethod('decodeKey');
$decodeKeyMethod->setAccessible(true);
$decodeKeyMethod->invoke($sender, 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 65, true);
try {
    $decodeKeyMethod->invoke($sender, rtrim(strtr(base64_encode("\x04" . str_repeat("\0", 64)), '+/', '-_'), '='), 65, true);
    fwrite(STDERR, "Invalid P-256 point test failed\n");
    exit(1);
} catch (Throwable $e) {
    if (!$e instanceof InvalidArgumentException) {
        throw $e;
    }
}
try {
    $decodeKeyMethod->invoke($sender, str_repeat('A', 21) . 'B', 16, false);
    fwrite(STDERR, "Non-canonical Base64URL test failed\n");
    exit(1);
} catch (Throwable $e) {
    if (!$e instanceof InvalidArgumentException) {
        throw $e;
    }
}
echo "P-256 and canonical Base64URL tests passed.\n";
$retryMethod = $reflection->getMethod('retryAfterSeconds');
$retryMethod->setAccessible(true);
if ($retryMethod->invoke($sender, "HTTP/1.1 429 Too Many Requests\r\nRetry-After: 17\r\n") !== 17) {
    fwrite(STDERR, "Retry-After test failed\n");
    exit(1);
}
echo "Retry-After test passed.\n";
$decode = static function (string $value): string {
    return base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
};
$hkdf = $reflection->getMethod('hkdf');
$hkdf->setAccessible(true);
$rfcIkm = $hkdf->invoke($sender, $decode('BTBZMqHH6r4Tts7J_aSIgg'), $decode('kyrL1jIIOHEzg3sM2ZWRHDRB62YACZhhSlknJ672kSs'), "WebPush: info\0" . $decode('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4') . $decode('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8'), 32);
if (!hash_equals($decode('S4lYMb_L0FxCeq0WhDx813KgSYqU26kOyzWUdsXYyrg'), $rfcIkm)) {
    fwrite(STDERR, "RFC 8291 HKDF test failed\n");
    exit(1);
}
echo "RFC 8291 HKDF test passed.\n";
$der = "\x30\x44\x02\x20" . str_repeat("\x01", 32) . "\x02\x20" . str_repeat("\x02", 32);
$derMethod = $reflection->getMethod('derSignatureToRaw');
$derMethod->setAccessible(true);
if ($derMethod->invoke($sender, $der) !== str_repeat("\x01", 32) . str_repeat("\x02", 32)) {
    fwrite(STDERR, "DER ECDSA conversion test failed\n");
    exit(1);
}
echo "DER ECDSA conversion test passed.\n";
function decode_rfc_base64url(string $value): string
{
    return base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
}

function encode_p256_private_key(string $private, string $public): string
{
    $der = "\x30\x77\x02\x01\x01\x04\x20" . $private
        . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"
        . "\xa1\x44\x03\x42\x00" . $public;
    return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
}

$uaPublic = decode_rfc_base64url('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4');
$asPublic = decode_rfc_base64url('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
$uaPrivate = decode_rfc_base64url('q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94');
$asPrivate = decode_rfc_base64url('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw');
$uaKey = openssl_pkey_get_private(encode_p256_private_key($uaPrivate, $uaPublic));
$asKey = openssl_pkey_get_private(encode_p256_private_key($asPrivate, $asPublic));
if ($uaKey === false || $asKey === false) {
    fwrite(STDERR, "INCONCLUSIVE: OpenSSL could not parse RFC 8291 EC keys.\n");
    while ($error = openssl_error_string()) {
        fwrite(STDERR, $error . "\n");
    }
    exit(2);
}
$ecPublicPem = $reflection->getMethod('ecPublicPem');
$ecPublicPem->setAccessible(true);
$shared = openssl_pkey_derive(openssl_pkey_get_public($ecPublicPem->invoke($sender, $uaPublic)), $asKey, 32);
$reverseShared = openssl_pkey_derive(openssl_pkey_get_public($ecPublicPem->invoke($sender, $asPublic)), $uaKey, 32);
if ($shared === false || $reverseShared === false || !hash_equals($shared, $reverseShared) || !hash_equals(decode_rfc_base64url('kyrL1jIIOHEzg3sM2ZWRHDRB62YACZhhSlknJ672kSs'), $shared)) {
    fwrite(STDERR, "RFC 8291 ECDH shared secret test failed\n");
    exit(1);
}
echo "RFC 8291 ECDH shared secret test passed.\n";

$auth = decode_rfc_base64url('BTBZMqHH6r4Tts7J_aSIgg');
$ikm = $hkdf->invoke($sender, $auth, $shared, "WebPush: info\0" . $uaPublic . $asPublic, 32);
if (!hash_equals(decode_rfc_base64url('S4lYMb_L0FxCeq0WhDx813KgSYqU26kOyzWUdsXYyrg'), $ikm)) {
    fwrite(STDERR, "RFC 8291 IKM test failed\n");
    exit(1);
}
$salt = decode_rfc_base64url('DGv6ra1nlYgDCS1FRnbzlw');
$prk = hash_hmac('sha256', $ikm, $salt, true);
$expand = $reflection->getMethod('hkdfExpand');
$expand->setAccessible(true);
$cek = $expand->invoke($sender, $prk, "Content-Encoding: aes128gcm\0", 16);
$nonce = $expand->invoke($sender, $prk, "Content-Encoding: nonce\0", 12);
if (!hash_equals(decode_rfc_base64url('oIhVW04MRdy2XN9CiKLxTg'), $cek) || !hash_equals(decode_rfc_base64url('4h_95klXJ5E_qnoN'), $nonce)) {
    fwrite(STDERR, "RFC 8291 CEK/nonce test failed\n");
    exit(1);
}
$payload = decode_rfc_base64url('V2hlbiBJIGdyb3cgdXAsIEkgd2FudCB0byBiZSBhIHdhdGVybWVsb24');
$tag = '';
$ciphertext = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
$expectedCiphertext = decode_rfc_base64url('8pfeW0KbunFT06SuDKoJH9Ql87S1QUrdirN6GcG7sFz1y1sqLgVi1VhjVkHsUoEsbI_0LpXMuGvnzQ');
if ($ciphertext === false || !hash_equals($expectedCiphertext, $ciphertext . $tag)) {
    fwrite(STDERR, "RFC 8291 aes128gcm encryption test failed\n");
    exit(1);
}
$record = $salt . pack('N', 4096) . chr(strlen($asPublic)) . $asPublic . $ciphertext . $tag;
$recordSalt = substr($record, 0, 16);
$recordSize = unpack('N', substr($record, 16, 4))[1];
$recordKeyIdLength = ord($record[20]);
$recordKeyId = substr($record, 21, $recordKeyIdLength);
$recordCiphertext = substr($record, 21 + $recordKeyIdLength);
$recordTag = substr($recordCiphertext, -16);
$recordBody = substr($recordCiphertext, 0, -16);
$decrypted = openssl_decrypt($recordBody, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $recordTag);
if ($recordSalt !== $salt || $recordSize !== 4096 || $recordKeyId !== $asPublic || $decrypted !== $payload . "\x02") {
    fwrite(STDERR, "RFC 8291 aes128gcm record/decryption test failed\n");
    exit(1);
}
echo "RFC 8291 aes128gcm encryption and decryption test passed.\n";
