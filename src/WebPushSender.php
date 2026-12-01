<?php
declare(strict_types=1);

final class PushDeliveryException extends RuntimeException
{
    public function __construct(string $message, private readonly int $httpStatus = 0, private readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->httpStatus;
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }
}

/** Minimal aes128gcm Web Push sender using PHP OpenSSL and cURL. */
final class WebPushSender
{
    public function send(array $subscription, array $payload): int
    {
        $vapid = $this->vapidConfig();
        $endpoint = PushEndpoint::resolve((string)($subscription['endpoint'] ?? ''));
        $clientPublic = $this->decodeKey((string)($subscription['p256dh_key'] ?? ''), 65, true);
        $auth = $this->decodeKey((string)($subscription['auth_key'] ?? ''), 16, false);
        if ((string)($subscription['content_encoding'] ?? 'aes128gcm') !== 'aes128gcm') {
            throw new InvalidArgumentException('Поддерживается только aes128gcm.');
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $encrypted = $this->encrypt($json, $clientPublic, $auth, $vapid['public']);
        $audienceHost = str_contains($endpoint['host'], ':') ? '[' . $endpoint['host'] . ']' : $endpoint['host'];
        $audience = 'https://' . $audienceHost . ($endpoint['port'] === 443 ? '' : ':' . $endpoint['port']);
        $jwt = $this->jwt($audience, $vapid['subject'], $vapid['private']);
        $ch = curl_init((string)$endpoint['endpoint']);
        if ($ch === false) {
            throw new PushDeliveryException('Не удалось инициализировать cURL.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $encrypted,
            CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 300', 'Authorization: vapid t=' . $jwt . ', k=' . $vapid['publicEncoded']],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => $endpoint['resolve'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new PushDeliveryException('Ошибка запроса к push-сервису: ' . $error);
        }
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headers = substr((string)$response, 0, $headerSize);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status < 200 || $status >= 300) {
            throw new PushDeliveryException('Push-сервис вернул HTTP ' . $status . '.', $status, $this->retryAfterSeconds($headers));
        }
        return $status;
    }

    private function vapidConfig(): array
    {
        $privatePem = (string)cfg('push.vapid_private_key', '');
        $publicEncoded = (string)cfg('push.vapid_public_key', '');
        $subject = (string)cfg('push.vapid_subject', '');
        $public = $this->decodeKey($publicEncoded, 65, true);
        $subjectUrl = parse_url($subject);
        $validSubjectUrl = is_array($subjectUrl) && strtolower((string)($subjectUrl['scheme'] ?? '')) === 'https' && !empty($subjectUrl['host']);
        if (!preg_match('/^mailto:[^@\s]+@[^@\s]+$/i', $subject) && !$validSubjectUrl) {
            throw new InvalidArgumentException('Некорректный VAPID subject.');
        }
        $private = $privatePem === '' ? false : openssl_pkey_get_private($privatePem);
        $details = $private === false ? false : openssl_pkey_get_details($private);
        $derived = is_array($details) ? "\x04" . ($details['ec']['x'] ?? '') . ($details['ec']['y'] ?? '') : '';
        if ($private === false || strlen($derived) !== 65 || !hash_equals($public, $derived)) {
            throw new InvalidArgumentException('VAPID public/private key не соответствуют друг другу.');
        }
        return ['private' => $private, 'public' => $public, 'publicEncoded' => $publicEncoded, 'subject' => $subject];
    }

    private function encrypt(string $plaintext, string $clientPublic, string $auth, string $applicationPublic): string
    {
        if (strlen($plaintext) > 3993) {
            throw new InvalidArgumentException('Push-сообщение слишком большое.');
        }
        $ephemeral = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($ephemeral === false) {
            throw new RuntimeException('Не удалось создать временный EC-ключ.');
        }
        $details = openssl_pkey_get_details($ephemeral);
        $ephemeralPublic = "\x04" . ($details['ec']['x'] ?? '') . ($details['ec']['y'] ?? '');
        $peer = openssl_pkey_get_public($this->ecPublicPem($clientPublic));
        $shared = $peer === false ? false : openssl_pkey_derive($peer, $ephemeral, 32);
        if ($shared === false || strlen($ephemeralPublic) !== 65) {
            throw new RuntimeException('Не удалось выполнить ECDH.');
        }
        $ikm = $this->hkdf($auth, $shared, "WebPush: info\0" . $clientPublic . $applicationPublic, 32);
        $salt = random_bytes(16);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = $this->hkdfExpand($prk, "Content-Encoding: aes128gcm\0", 16);
        $nonce = $this->hkdfExpand($prk, "Content-Encoding: nonce\0", 12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false) {
            throw new RuntimeException('Не удалось зашифровать Push-сообщение.');
        }
        return $salt . pack('N', 4096) . chr(strlen($ephemeralPublic)) . $ephemeralPublic . $ciphertext . $tag;
    }

    private function jwt(string $audience, string $subject, OpenSSLAsymmetricKey $privateKey): string
    {
        $header = $this->b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_THROW_ON_ERROR));
        $claims = $this->b64(json_encode(['aud' => $audience, 'exp' => time() + 43200, 'sub' => $subject], JSON_THROW_ON_ERROR));
        $input = $header . '.' . $claims;
        $signature = '';
        if (!openssl_sign($input, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Не удалось подписать VAPID JWT.');
        }
        return $input . '.' . $this->b64($this->derSignatureToRaw($signature));
    }

    private function ecPublicPem(string $raw): string
    {
        $der = hex2bin('3059301306072A8648CE3D020106082A8648CE3D030107034200') . $raw;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private function derSignatureToRaw(string $der): string
    {
        $offset = 0;
        $read = static function (int $tag) use ($der, &$offset): string {
            if (!isset($der[$offset]) || ord($der[$offset++]) !== $tag || !isset($der[$offset])) {
                throw new RuntimeException('Некорректная DER-подпись.');
            }
            $length = ord($der[$offset++]);
            if (($length & 0x80) !== 0) {
                $bytes = $length & 0x7f;
                if ($bytes < 1 || $bytes > 2 || $offset + $bytes > strlen($der)) {
                    throw new RuntimeException('Некорректная длина DER-подписи.');
                }
                $length = 0;
                for ($i = 0; $i < $bytes; $i++) {
                    $length = ($length << 8) | ord($der[$offset++]);
                }
            }
            if ($length < 1 || $offset + $length > strlen($der)) {
                throw new RuntimeException('Поврежденное значение DER-подписи.');
            }
            $value = substr($der, $offset, $length);
            $offset += $length;
            return $value;
        };
        $sequence = $read(0x30);
        $inner = 0;
        $r = $this->derInteger($sequence, $inner);
        $s = $this->derInteger($sequence, $inner);
        if ($inner !== strlen($sequence)) {
            throw new RuntimeException('Лишние данные в DER-подписи.');
        }
        return $this->derPart($r) . $this->derPart($s);
    }

    private function derInteger(string $data, int &$offset): string
    {
        if (!isset($data[$offset]) || ord($data[$offset++]) !== 0x02 || !isset($data[$offset])) {
            throw new RuntimeException('Некорректное DER-число.');
        }
        $length = ord($data[$offset++]);
        if (($length & 0x80) !== 0 || $length < 1 || $offset + $length > strlen($data)) {
            throw new RuntimeException('Некорректная длина DER-числа.');
        }
        $value = substr($data, $offset, $length);
        $offset += $length;
        return ltrim($value, "\0");
    }

    private function derPart(string $value): string
    {
        if ($value === '' || strlen($value) > 32) {
            throw new RuntimeException('DER-число не помещается в P-256.');
        }
        return str_pad($value, 32, "\0", STR_PAD_LEFT);
    }

    private function hkdf(string $salt, string $ikm, string $info, int $length): string
    {
        return $this->hkdfExpand(hash_hmac('sha256', $ikm, $salt, true), $info, $length);
    }

    private function hkdfExpand(string $prk, string $info, int $length): string
    {
        $result = '';
        $previous = '';
        for ($i = 1; strlen($result) < $length; $i++) {
            $previous = hash_hmac('sha256', $previous . $info . chr($i), $prk, true);
            $result .= $previous;
        }
        return substr($result, 0, $length);
    }

    private function decodeKey(string $value, int $length, bool $uncompressed): string
    {
        $decoded = $this->decode($value);
        if (strlen($decoded) !== $length || ($uncompressed && $decoded[0] !== "\x04")) {
            throw new InvalidArgumentException('Некорректные ключи Push-подписки.');
        }
        if ($uncompressed && openssl_pkey_get_public($this->ecPublicPem($decoded)) === false) {
            throw new InvalidArgumentException('p256dh is not a valid P-256 point.');
        }
        return $decoded;
    }

    private function decode(string $value): string
    {
        if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value) || strlen($value) % 4 === 1) {
            throw new InvalidArgumentException('Некорректная base64url-строка.');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Некорректная base64url-строка.');
        }
        if (!hash_equals($value, rtrim(strtr(base64_encode($decoded), '+/', '-_'), '='))) {
            throw new InvalidArgumentException('Non-canonical base64url string.');
        }
        return $decoded;
    }

    private function retryAfterSeconds(string $headers): ?int
    {
        if (!preg_match('/^Retry-After:\s*(.+)$/im', $headers, $matches)) {
            return null;
        }
        $value = trim($matches[1]);
        if (ctype_digit($value)) {
            return max(0, (int)$value);
        }
        $timestamp = strtotime($value);
        return $timestamp === false ? null : max(0, $timestamp - time());
    }

    private function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
