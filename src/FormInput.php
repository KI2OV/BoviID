<?php
declare(strict_types=1);

/**
 * Shared field validation for manual entry forms (milk tests, treatments...).
 * Every method appends a Russian message to $errors and returns null on
 * failure, so forms stay thin and messages are consistent across pages.
 */
final class FormInput
{
    /** Strict input formats: DD.MM.YYYY or YYYY-MM-DD (four-digit year only). */
    public const DATE_REGEX = '/^(\d{2}\.\d{2}\.\d{4}|\d{4}-\d{2}-\d{2})$/';

    /**
     * Date with a strict format check first (two-digit years and slash formats
     * never reach the converter), then conversion by the single date class.
     */
    public static function date(string $raw, array &$errors, string $label, string $requiredMessage): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            $errors[] = $requiredMessage;
            return null;
        }
        if (!preg_match(self::DATE_REGEX, $raw)) {
            $errors[] = 'Формат даты — ДД.ММ.ГГГГ или ГГГГ-ММ-ДД.';
            return null;
        }
        $date = ValueNormalizer::date($raw);
        if ($date === null) {
            $errors[] = 'Такой даты нет в календаре.';
            return null;
        }
        return $date;
    }

    /**
     * A past event date: not in the future, not before the birth date
     * (skipped when the birth date is unknown).
     */
    public static function checkDateRange(string $date, ?string $birthDate, array &$errors, string $label): void
    {
        if ($date > date('Y-m-d')) {
            $errors[] = $label . ' не может быть позже сегодняшнего дня.';
        } elseif ($birthDate !== null && $birthDate !== '' && $birthDate !== '0000-00-00' && $date < $birthDate) {
            $errors[] = $label . ' не может быть раньше даты рождения животного.';
        }
    }

    /**
     * Decimal with comma or dot as separator.
     *
     * @return float|null null on failure (the error is appended to $errors)
     */
    public static function decimal(
        string $raw,
        bool $required,
        string $label,
        float $min,
        float $max,
        int $decimals,
        array &$errors
    ): ?float {
        $raw = trim(str_replace([' ', ' '], '', $raw));
        if ($raw === '') {
            if ($required) {
                $errors[] = 'Укажите ' . $label . '.';
            }
            return null;
        }
        $raw = str_replace(',', '.', $raw);
        if (!preg_match('/^\d+(\.\d+)?$/', $raw)) {
            $errors[] = 'Значение «' . $label . '» должно быть числом.';
            return null;
        }
        // No silent rounding: reject more decimal places than the column stores.
        if ($decimals > 0) {
            $dot = strpos($raw, '.');
            if ($dot !== false && strlen($raw) - $dot - 1 > $decimals) {
                $errors[] = 'Значение «' . $label . '» — не более ' . $decimals . ' знаков после запятой.';
                return null;
            }
        }
        $value = (float)$raw;
        if ($value < $min || $value > $max) {
            $errors[] = 'Значение «' . $label . '» должно быть от '
                . number_format($min, $decimals, ',', ' ') . ' до ' . number_format($max, $decimals, ',', ' ') . '.';
            return null;
        }
        return $value;
    }

    /**
     * Non-negative integer, no decimals. An empty value is null (not 0),
     * so a stored 0 is always an explicit "0".
     *
     * @return int|null null on failure or for an empty optional value
     */
    public static function integer(
        string $raw,
        bool $required,
        string $label,
        int $min,
        int $max,
        array &$errors
    ): ?int {
        $raw = trim(str_replace([' ', ' '], '', $raw));
        if ($raw === '') {
            if ($required) {
                $errors[] = 'Укажите ' . $label . '.';
            }
            return null;
        }
        if (!preg_match('/^\d{1,5}$/', $raw)) {
            $errors[] = 'Значение «' . $label . '» должно быть целым неотрицательным числом.';
            return null;
        }
        $value = (int)$raw;
        if ($value < $min || $value > $max) {
            $errors[] = 'Значение «' . $label . '» должно быть от ' . $min . ' до ' . $max . '.';
            return null;
        }
        return $value;
    }

    /**
     * Plain text with a hard length limit. An empty value is null (NULL in DB).
     *
     * @return string|null null on failure or for an empty optional value
     */
    public static function text(
        string $raw,
        bool $required,
        string $label,
        int $maxLen,
        array &$errors
    ): ?string {
        $raw = trim($raw);
        if ($raw === '') {
            if ($required) {
                $errors[] = 'Укажите ' . $label . '.';
            }
            return null;
        }
        if (mb_strlen($raw) > $maxLen) {
            $errors[] = 'Значение «' . $label . '» — не более ' . $maxLen . ' символов.';
            return null;
        }
        return $raw;
    }
}
