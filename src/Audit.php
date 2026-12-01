<?php
declare(strict_types=1);

/**
 * Change journal. Every write through the API calls Audit::log().
 * Displayed in the animal passport ("Журнал изменений").
 */
final class Audit
{
    public static function log(
        string $entity,
        ?int $entityId,
        string $action,
        array $details = [],
        string $source = 'app',
        ?int $animalId = null
    ): void {
        $user = Auth::user();
        Db::run(
            'INSERT INTO audit_log
                (farm_id, user_id, user_name, user_role, source, animal_id, entity, entity_id, action, details)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                (int)($user['farm_id'] ?? cfg('farm_id', 1)),
                $user['id'] ?? null,
                $user['full_name'] ?? 'Система',
                $user['role'] ?? null,
                $source,
                $animalId,
                $entity,
                $entityId,
                $action,
                $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
            ]
        );
    }
}
