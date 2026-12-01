<?php
declare(strict_types=1);

/** Validates a push endpoint and pins its DNS answers for the subsequent request. */
final class PushEndpoint
{
    public static function resolve(string $endpoint): array
    {
        if ($endpoint === '' || strlen($endpoint) > 2048 || filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Некорректный Push endpoint.');
        }

        $parts = parse_url($endpoint);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        $port = (int)($parts['port'] ?? 443);
        if ($scheme !== 'https' || $host === '' || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Push endpoint должен быть HTTPS-адресом без учетных данных.');
        }
        if (array_key_exists('user', $parts)) {
            throw new InvalidArgumentException('Push endpoint не должен содержать user.');
        }
        if (array_key_exists('pass', $parts)) {
            throw new InvalidArgumentException('Push endpoint не должен содержать pass.');
        }
        if (array_key_exists('fragment', $parts)) {
            throw new InvalidArgumentException('Push endpoint должен быть HTTPS-адресом без учетных данных.');
        }
        if (str_ends_with($host, '.')) {
            throw new InvalidArgumentException('Push endpoint не должен содержать завершающую точку hostname.');
        }

        self::rejectReservedHostname($host);
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : self::resolveHostname($host);
        foreach ($addresses as $address) {
            if (self::isReservedAddress($address)) {
                throw new InvalidArgumentException('Push endpoint указывает на локальный или зарезервированный адрес.');
            }
        }

        $resolve = [];
        foreach ($addresses as $address) {
            $resolveHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
            $resolve[] = $resolveHost . ':' . $port . ':' . (str_contains($address, ':') ? '[' . $address . ']' : $address);
        }
        return ['endpoint' => $endpoint, 'host' => $host, 'port' => $port, 'addresses' => $addresses, 'resolve' => $resolve];
    }

    private static function resolveHostname(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false || preg_match('/\.(?:localhost|local|internal|test|invalid|example)$/i', $host)) {
            throw new InvalidArgumentException('Некорректный hostname Push endpoint.');
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records)) {
            throw new InvalidArgumentException('Не удалось разрешить hostname Push endpoint.');
        }
        $addresses = [];
        foreach ($records as $record) {
            $address = (string)($record['ip'] ?? $record['ipv6'] ?? '');
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $addresses[$address] = $address;
            }
        }
        if ($addresses === []) {
            throw new InvalidArgumentException('Hostname Push endpoint не имеет IP-адресов.');
        }
        return array_values($addresses);
    }

    private static function rejectReservedHostname(string $host): void
    {
        $lower = strtolower($host);
        if ($lower === 'localhost' || preg_match('/\.(?:localhost|local|internal|test|invalid|example)$/i', $lower)) {
            throw new InvalidArgumentException('Локальный hostname запрещен для Push endpoint.');
        }
    }

    private static function isReservedAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
        foreach ([
            '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
            '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
            '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
            '::/128', '::1/128', 'fc00::/7', 'fe80::/10', '2001:db8::/32', 'ff00::/8',
        ] as $cidr) {
            [$network, $prefix] = explode('/', $cidr, 2);
            $packedAddress = inet_pton($address);
            $packedNetwork = inet_pton($network);
            $prefix = (int)$prefix;
            if ($packedAddress === false || $packedNetwork === false || strlen($packedAddress) !== strlen($packedNetwork)) {
                continue;
            }
            $fullBytes = intdiv($prefix, 8);
            if (substr($packedAddress, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
                continue;
            }
            $remaining = $prefix % 8;
            if ($remaining === 0 || (ord($packedAddress[$fullBytes]) >> (8 - $remaining)) === (ord($packedNetwork[$fullBytes]) >> (8 - $remaining))) {
                return true;
            }
        }
        return false;
    }
}
