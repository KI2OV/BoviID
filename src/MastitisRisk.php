<?php
declare(strict_types=1);

/**
 * Empirical mastitis risk by somatic cell count.
 *
 * The table is trained offline (tests/milk_model/train.py) on the farm's own
 * data: for every control test it measures how often a mastitis record appeared
 * in the next 45 days. Shipped as src/rules/mastitis_risk.json, so the numbers
 * can be audited and retrained without touching code.
 *
 * This is a signal for inspection, not a diagnosis: the band rate is a base
 * rate for the whole herd, not an individual guarantee.
 */
final class MastitisRisk
{
    private const FILE = __DIR__ . '/rules/mastitis_risk.json';
    private static ?array $doc = null;

    /** @return array<string, mixed>|null */
    public static function doc(): ?array
    {
        if (self::$doc !== null) {
            return self::$doc;
        }
        $raw = file_exists(self::FILE) ? file_get_contents(self::FILE) : false;
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['bands']) || !is_array($data['bands'])) {
            return null;
        }
        return self::$doc = $data;
    }

    /** @return list<array<string,mixed>> */
    public static function bands(): array
    {
        $doc = self::doc();
        return $doc === null ? [] : array_values($doc['bands']);
    }

    /** @return array<string,mixed>|null */
    public static function bandFor(?int $sccThousand): ?array
    {
        if ($sccThousand === null) {
            return null;
        }
        foreach (self::bands() as $band) {
            $from = (int)$band['from'];
            $to = $band['to'] === null ? null : (int)$band['to'];
            if ($sccThousand >= $from && ($to === null || $sccThousand <= $to)) {
                return $band;
            }
        }
        return null;
    }

    /** Risk in percent (0-100), or null when there is no SCC. */
    public static function ratePercent(?int $sccThousand): ?float
    {
        $band = self::bandFor($sccThousand);
        return $band === null ? null : round((float)$band['rate'] * 100, 1);
    }

    /** Human-readable band label, e.g. "800–1499". */
    public static function labelFor(?int $sccThousand): ?string
    {
        $band = self::bandFor($sccThousand);
        return $band === null ? null : (string)$band['label'];
    }
}
