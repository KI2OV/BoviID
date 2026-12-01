<?php
declare(strict_types=1);

/**
 * Strict parsing of HTTP query parameters for API endpoints.
 * Array values (e.g. q[]=x) and non-integer numbers come back as null so the
 * caller can answer 400 instead of crashing or injecting into SQL.
 */
final class ApiInput
{
    /**
     * Scalar string parameter, trimmed.
     *
     * @return string|null null when the key is an array or non-scalar
     */
    public static function string(array $params, string $key, string $default = ''): ?string
    {
        if (!array_key_exists($key, $params)) {
            return $default;
        }
        $value = $params[$key];
        if (is_array($value)) {
            return null;
        }
        return is_scalar($value) ? trim((string)$value) : $default;
    }

    /**
     * Non-negative integer parameter (digits only, up to 9 digits).
     *
     * @return int|null null when the value is present but invalid; $default when absent
     */
    public static function nonNegativeInt(array $params, string $key, int $default = 0): ?int
    {
        $value = self::string($params, $key, '');
        if ($value === null) {
            return null;
        }
        if ($value === '') {
            return $default;
        }
        if (!preg_match('/^\d{1,9}$/', $value)) {
            return null;
        }
        return (int)$value;
    }
}
