<?php
declare(strict_types=1);

/**
 * Normalization of messy source values (dates, numbers, ИНЖ, enum synonyms).
 * Canonical synonyms live in the `aliases` table; this class only looks them up.
 *
 * Writes performed during an import are journaled (ImportJournal), so a batch can be
 * rolled back later: aliases created or changed by the batch are tracked together with
 * the canonical rows they point to.
 */
final class ValueNormalizer
{
    private static ?array $aliases = null;

    /** Drop the alias cache (after a rolled-back transaction the cached ids may not exist). */
    public static function resetCache(): void
    {
        self::$aliases = null;
    }

    /** Replace non-breaking spaces so that "1 001" and "1\u{00A0}001" behave the same. */
    private static function clean(string $value): string
    {
        return str_replace(["\xC2\xA0", "\xE2\x80\xAF"], ' ', $value);
    }

    /** Normalized lookup key: lowercase, ё -> е, single spaces, no trailing dot. */
    public static function key(?string $value): string
    {
        $s = trim(self::clean((string)$value));
        $s = mb_strtolower($s, 'UTF-8');
        $s = str_replace('ё', 'е', $s);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        $s = rtrim($s, " .\t\n\r");
        return $s;
    }

    public static function text($value): ?string
    {
        $s = trim(self::clean((string)$value));
        if ($s === '' || $s === '-') {
            return null;
        }
        return $s;
    }

    /** Parse any date format used in the source file into YYYY-MM-DD. */
    public static function date($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        // Excel serial date (1900 date system), as a number or a numeric string.
        if (is_int($value) || is_float($value)
            || (is_string($value) && preg_match('/^\d{5,6}(\.\d+)?$/', trim($value)))) {
            $serial = (float)$value;
            if ($serial > 20000 && $serial < 80000) {
                $ts = (int)round(($serial - 25569) * 86400);
                return gmdate('Y-m-d', $ts);
            }
            return null;
        }
        $s = trim(self::clean((string)$value));
        if ($s === '' || $s === '-') {
            return null;
        }
        $s = preg_replace('/[ T].*$/', '', $s) ?? $s; // drop time part

        $formats = [
            'Y-m-d', 'd.m.Y', 'd.m.y', 'd/m/Y', 'd/m/y',
            'm/d/Y', 'm/d/y', 'Y/m/d', 'd-m-Y',
        ];
        foreach ($formats as $format) {
            $dt = DateTime::createFromFormat('!' . $format, $s);
            if ($dt === false) {
                continue;
            }
            $errors = DateTime::getLastErrors();
            if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }
            // "Y" also accepts two digits (23.04.22 -> year 0022). Skip, so that the "y" format handles it.
            if ((int)$dt->format('Y') < 1900) {
                continue;
            }
            return $dt->format('Y-m-d');
        }
        return null;
    }

    public static function int($value): ?int
    {
        $s = trim(self::clean((string)$value));
        if ($s === '' || $s === '-') {
            return null;
        }
        $s = str_replace([' ', ','], ['', '.'], $s);
        if (!is_numeric($s)) {
            return null;
        }
        return (int)round((float)$s);
    }

    public static function decimal($value): ?float
    {
        $s = trim(self::clean((string)$value));
        if ($s === '' || $s === '-') {
            return null;
        }
        $s = str_replace([' ', ','], ['', '.'], $s);
        return is_numeric($s) ? (float)$s : null;
    }

    /**
     * Inventory number: source has "1001.0" floats. Not unique across the farm!
     */
    public static function invNo($value): ?int
    {
        return self::int($value);
    }

    /**
     * Individual animal number (ИНЖ). The only reliable identity key, but the source
     * contains spaces, hyphens, lowercase ("KZ T 000000001", "kzt000000001") and a lost
     * "KZ" prefix ("T154869791", ~1800 rows in the vet procedures sheet).
     *
     * @return array{value: string|null, valid: bool}
     */
    public static function inzh($value): array
    {
        $raw = trim(self::clean((string)$value));
        if ($raw === '' || $raw === '-') {
            return ['value' => null, 'valid' => false];
        }
        // Drop regular/non-breaking spaces and hyphen variants: "KZ T 000000001" -> "KZT000000001".
        $clean = strtoupper(preg_replace('/[\s\-\x{2013}\x{2014}]+/u', '', $raw) ?? $raw);
        // Restore the lost "KZ" prefix: "T123456789" -> "KZT123456789".
        if (preg_match('/^T\d{9}$/', $clean)) {
            $clean = 'KZ' . $clean;
        }
        return ['value' => $clean, 'valid' => (bool)preg_match('/^KZT\d{9}$/', $clean)];
    }

    /** Map "тёлка"/"т"/"F" to F, "бычок"/"б"/"M" to M. */
    public static function sex($value, ?ImportJournal $journal = null): ?string
    {
        $alias = self::alias('calf_sex', (string)$value, $journal);
        if ($alias !== null && $alias['target_code'] !== null) {
            return $alias['target_code'];
        }
        // Keys are compared after key(): lowercase, ё -> е.
        $key = self::key((string)$value);
        $map = [
            'т' => 'F', 'телка' => 'F', 'телочка' => 'F', 'ж' => 'F', 'f' => 'F', 'female' => 'F',
            'б' => 'M', 'бычок' => 'M', 'м' => 'M', 'm' => 'M', 'male' => 'M',
        ];
        return $map[$key] ?? null;
    }

    /**
     * Load the alias cache once per request.
     * Rows are normalized on load too: legacy rows may still contain a trailing dot or ё.
     */
    private static function loadAliases(): void
    {
        if (self::$aliases !== null) {
            return;
        }
        self::$aliases = [];
        $farmId = (int)cfg('farm_id', 1);
        $rows = Db::all(
            'SELECT id, domain, alias_norm, target_id, target_code, import_batch_id FROM aliases WHERE farm_id = ?',
            [$farmId]
        );
        foreach ($rows as $row) {
            $aliasKey = self::key((string)$row['alias_norm']);
            if ($aliasKey === '') {
                continue;
            }
            self::$aliases[$row['domain']][$aliasKey] = [
                'target_id' => $row['target_id'] !== null ? (int)$row['target_id'] : null,
                'target_code' => $row['target_code'],
                'id' => (int)$row['id'],
                'import_batch_id' => $row['import_batch_id'] !== null ? (int)$row['import_batch_id'] : null,
            ];
        }
    }

    /** Look up an alias and record dependencies on its latest writer and target. */
    public static function alias(string $domain, $value, ?ImportJournal $journal = null): ?array
    {
        $key = self::key((string)$value);
        if ($key === '') {
            return null;
        }
        self::loadAliases();
        $alias = self::$aliases[$domain][$key] ?? null;
        if ($alias === null || $journal === null) {
            return $alias;
        }
        if (!empty($alias['id'])) {
            $producer = $journal->producerBatch('aliases', (int)$alias['id']);
            if ($producer !== null && $producer !== $journal->batchId()) {
                $journal->recordDependency($producer, 'aliases', (int)$alias['id'], 'alias_lookup');
            }
        }
        $targetType = ['breed' => 'breeds', 'group' => 'herd_groups', 'diagnosis' => 'diagnoses', 'bull' => 'bulls'][$domain] ?? null;
        if ($targetType !== null && !empty($alias['target_id'])) {
            $producer = $journal->producerBatch($targetType, (int)$alias['target_id']);
            if ($producer !== null && $producer !== $journal->batchId()) {
                $journal->recordDependency($producer, $targetType, (int)$alias['target_id'], 'alias_target_lookup');
            }
        }
        return $alias;
    }

    /** Insert or update a canonical alias; import-owned mutations are journaled. */
    public static function addAlias(string $domain, string $alias, ?int $targetId, ?string $targetCode, ?ImportJournal $journal = null): void
    {
        $key = self::key($alias);
        if ($key === '') {
            return;
        }
        $farmId = (int)cfg('farm_id', 1);
        $existing = Db::one(
            'SELECT * FROM aliases WHERE farm_id = ? AND domain = ? AND alias_norm = ? FOR UPDATE',
            [$farmId, $domain, $key]
        );
        $after = ['target_id' => $targetId, 'target_code' => $targetCode];
        if ($existing === null) {
            $data = [
                'farm_id' => $farmId,
                'domain' => $domain,
                'alias_norm' => $key,
                'target_id' => $targetId,
                'target_code' => $targetCode,
            ];
            if ($journal !== null) {
                $data['import_batch_id'] = $journal->batchId();
            }
            $id = Db::insert('aliases', $data);
            if ($journal !== null) {
                $journal->recordCreate('aliases', $id);
            }
            $ownerBatchId = $journal !== null ? $journal->batchId() : null;
        } else {
            $id = (int)$existing['id'];
            $ownerBatchId = $existing['import_batch_id'] !== null ? (int)$existing['import_batch_id'] : null;
            $sameTargetId = ($existing['target_id'] === null && $targetId === null)
                || ($existing['target_id'] !== null && $targetId !== null && (int)$existing['target_id'] === $targetId);
            if (!$sameTargetId || $existing['target_code'] !== $targetCode) {
                if ($journal !== null) {
                    $journal->updateRow('aliases', $id, $after);
                } else {
                    Db::run(
                        'UPDATE aliases SET target_id = ?, target_code = ? WHERE id = ? AND farm_id = ?',
                        [$targetId, $targetCode, $id, $farmId]
                    );
                }
            }
        }
        if ($journal !== null && $targetId !== null) {
            $targetType = ['breed' => 'breeds', 'group' => 'herd_groups', 'diagnosis' => 'diagnoses', 'bull' => 'bulls'][$domain] ?? null;
            if ($targetType !== null) {
                $producer = $journal->producerBatch($targetType, $targetId);
                if ($producer !== null && $producer !== $journal->batchId()) {
                    $journal->recordDependency($producer, $targetType, $targetId, 'alias_target');
                }
            }
        }
        self::$aliases ??= [];
        self::$aliases[$domain][$key] = $after + ['id' => $id, 'import_batch_id' => $ownerBatchId];
    }
}
