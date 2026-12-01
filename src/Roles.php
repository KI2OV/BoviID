<?php
declare(strict_types=1);

/**
 * Role management for the admin UI (pages/roles.php).
 *
 * System roles (is_system = 1) are read-only through this class: they can be
 * listed and viewed, but never renamed, disabled, deleted or re-permissioned.
 * Custom roles are fully manageable; every change runs in one transaction
 * together with Audit::log().
 *
 * Rules enforced here (server-side, not in the UI):
 *  - only permission codes from src/Permissions.php are accepted, and only
 *    grantable ones: admin-module rights can never reach a custom role;
 *  - a role assigned to users cannot be deleted until they are reassigned;
 *  - the composite FK users(farm_id, role) -> roles(farm_id, code) makes the
 *    database itself refuse to delete a referenced role (defence in depth);
 *  - role codes are generated (r + random hex) and never change afterwards,
 *    so users.role stays stable.
 */
final class Roles
{
    /** All roles of a farm with user and permission counts. */
    public static function all(int $farmId): array
    {
        return Db::all(
            'SELECT r.id, r.code, r.name, r.description, r.is_system, r.is_active,
                    r.created_at, r.updated_at,
                    (SELECT COUNT(*) FROM users u WHERE u.farm_id = r.farm_id AND u.role = r.code) AS users_count,
                    (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS perms_count
               FROM roles r
              WHERE r.farm_id = ?
              ORDER BY r.is_system DESC, r.name',
            [$farmId]
        );
    }

    public static function find(int $farmId, int $id): ?array
    {
        return Db::one(
            'SELECT id, code, name, description, is_system, is_active, created_at, updated_at
               FROM roles WHERE id = ? AND farm_id = ? LIMIT 1',
            [$id, $farmId]
        );
    }

    /** @return list<string> permission codes granted to the role */
    public static function permissions(int $roleId): array
    {
        $rows = Db::all(
            'SELECT p.code FROM role_permissions rp
               JOIN permissions p ON p.id = rp.permission_id
              WHERE rp.role_id = ?
              ORDER BY p.code',
            [$roleId]
        );
        return array_map(static fn (array $row): string => (string)$row['code'], $rows);
    }

    /**
     * Roles an administrator may assign to a user: every system role plus
     * active custom roles (a disabled role can neither be assigned nor kept
     * in new assignments; already assigned users keep it until reassigned,
     * but with zero permissions — see Auth::permissions()).
     */
    public static function assignable(int $farmId): array
    {
        return Db::all(
            'SELECT r.id, r.code, r.name, r.description, r.is_system, r.is_active,
                    (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS perms_count,
                    EXISTS(SELECT 1 FROM role_permissions rp
                             JOIN permissions p ON p.id = rp.permission_id
                            WHERE rp.role_id = r.id AND p.code = ?) AS has_import
               FROM roles r
              WHERE r.farm_id = ? AND (r.is_system = 1 OR r.is_active = 1)
              ORDER BY r.is_system DESC, r.name',
            ['import.use', $farmId]
        );
    }

    /** @return list<string> */
    public static function assignableCodes(int $farmId): array
    {
        return array_map(
            static fn (array $row): string => (string)$row['code'],
            self::assignable($farmId)
        );
    }

    /** Display name of a role code in this farm (fallback: null). */
    public static function nameOf(int $farmId, string $code): ?string
    {
        $value = Db::value(
            'SELECT name FROM roles WHERE farm_id = ? AND code = ? LIMIT 1',
            [$farmId, $code]
        );
        return $value === null ? null : (string)$value;
    }

    /**
     * Create a custom role with the given permissions (empty = no rights yet).
     *
     * @param list<string> $permCodes
     * @return int new role id
     * @throws DomainException with a Russian message when the role cannot be created
     */
    public static function create(int $farmId, string $name, string $description, array $permCodes): int
    {
        $name = self::validateName($name);
        $description = self::validateDescription($description);
        self::checkNameFree($farmId, $name, 0);
        $codes = self::validatePermissions($permCodes);

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $id = Db::insert('roles', [
                'farm_id' => $farmId,
                'code' => self::generateCode($farmId),
                'name' => $name,
                'description' => $description === '' ? null : $description,
                'is_system' => 0,
                'is_active' => 1,
            ]);
            self::syncPermissions($id, $codes);
            Audit::log('role', $id, 'create', [
                'name' => $name,
                'description' => $description,
                'permissions' => $codes,
            ]);
            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            $pdo->rollBack();
            self::rethrowDatabaseError($e);
        }
    }

    /**
     * Rename a custom role and/or replace its permission set.
     *
     * @param list<string> $permCodes
     * @throws DomainException with a Russian message when the change is forbidden
     */
    public static function update(int $farmId, int $roleId, string $name, string $description, array $permCodes): void
    {
        $name = self::validateName($name);
        $description = self::validateDescription($description);
        self::checkNameFree($farmId, $name, $roleId);
        $newPerms = self::validatePermissions($permCodes);

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $role = self::lockRole($farmId, $roleId);
            if ((int)$role['is_system'] === 1) {
                throw new DomainException('Системная роль недоступна для изменения.');
            }
            $oldPerms = self::permissions($roleId);

            $details = [];
            if ((string)$role['name'] !== $name) {
                $details['name'] = ['from' => (string)$role['name'], 'to' => $name];
            }
            if ((string)($role['description'] ?? '') !== $description) {
                $details['description'] = ['from' => (string)($role['description'] ?? ''), 'to' => $description];
            }
            $added = array_values(array_diff($newPerms, $oldPerms));
            $removed = array_values(array_diff($oldPerms, $newPerms));
            if ($added !== []) {
                $details['permissions_added'] = $added;
            }
            if ($removed !== []) {
                $details['permissions_removed'] = $removed;
            }
            if ($details === []) {
                $pdo->commit(); // nothing changed
                return;
            }

            Db::run(
                'UPDATE roles SET name = ?, description = ? WHERE id = ? AND farm_id = ?',
                [$name, $description === '' ? null : $description, $roleId, $farmId]
            );
            if ($added !== [] || $removed !== []) {
                self::syncPermissions($roleId, $newPerms);
            }
            // Name/description change -> "update"; permission-only change -> "permissions".
            $nameOrDescChanged = isset($details['name']) || isset($details['description']);
            Audit::log('role', $roleId, $nameOrDescChanged ? 'update' : 'permissions', $details);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            self::rethrowDatabaseError($e);
        }
    }

    /**
     * Enable / disable a custom role. A disabled role keeps its permissions
     * in the DB but grants nothing: Auth::permissions() skips inactive roles.
     *
     * @throws DomainException with a Russian message when the change is forbidden
     */
    public static function setActive(int $farmId, int $roleId, bool $active): void
    {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $role = self::lockRole($farmId, $roleId);
            if ((int)$role['is_system'] === 1) {
                throw new DomainException('Системную роль нельзя отключить.');
            }
            if ((int)$role['is_active'] === ($active ? 1 : 0)) {
                throw new DomainException($active ? 'Роль уже активна.' : 'Роль уже отключена.');
            }
            Db::run(
                'UPDATE roles SET is_active = ? WHERE id = ? AND farm_id = ?',
                [$active ? 1 : 0, $roleId, $farmId]
            );
            Audit::log('role', $roleId, $active ? 'enable' : 'disable', [
                'name' => (string)$role['name'],
                'is_active' => $active ? 1 : 0,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            self::rethrowDatabaseError($e);
        }
    }

    /**
     * Delete a custom role. Refused while users still hold it — they must be
     * reassigned first (and the FK refuses as well, even if someone deletes
     * rows by hand).
     *
     * @throws DomainException with a Russian message when the deletion is forbidden
     */
    public static function delete(int $farmId, int $roleId): void
    {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $role = self::lockRole($farmId, $roleId);
            if ((int)$role['is_system'] === 1) {
                throw new DomainException('Системную роль нельзя удалить.');
            }
            $usersCount = (int)Db::value(
                'SELECT COUNT(*) FROM users WHERE farm_id = ? AND role = ?',
                [$farmId, (string)$role['code']]
            );
            if ($usersCount > 0) {
                throw new DomainException(
                    'Роль назначена сотрудникам (' . $usersCount . ' чел.). Сначала переведите их на другую роль.'
                );
            }
            $perms = self::permissions($roleId);
            // role_permissions has ON DELETE CASCADE.
            Db::run('DELETE FROM roles WHERE id = ? AND farm_id = ?', [$roleId, $farmId]);
            Audit::log('role', $roleId, 'delete', [
                'name' => (string)$role['name'],
                'permissions' => $perms,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            self::rethrowDatabaseError($e);
        }
    }

    /** Name: 1–100 chars, trimmed. */
    private static function validateName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainException('Укажите название роли (до 100 символов).');
        }
        return $name;
    }

    /** Description: optional, max 255 chars. */
    private static function validateDescription(string $description): string
    {
        $description = trim($description);
        if (mb_strlen($description) > 255) {
            throw new DomainException('Описание: не длиннее 255 символов.');
        }
        return $description;
    }

    /** Role names are unique per farm (uq_role_name). */
    private static function checkNameFree(int $farmId, string $name, int $exceptId): void
    {
        $taken = Db::value(
            'SELECT id FROM roles WHERE farm_id = ? AND name = ? AND id <> ? LIMIT 1',
            [$farmId, $name, $exceptId]
        );
        if ($taken !== null) {
            throw new DomainException('Роль с таким названием уже есть.');
        }
    }

    /**
     * Keep only known, grantable codes (admin rights are rejected outright,
     * so a crafted POST can never hand a custom role administrative power).
     *
     * @param mixed $permCodes raw posted array
     * @return list<string> sorted unique codes
     * @throws DomainException on an unknown or non-grantable code
     */
    private static function validatePermissions($permCodes): array
    {
        if (!is_array($permCodes)) {
            $permCodes = [];
        }
        $clean = [];
        foreach ($permCodes as $code) {
            if (!is_scalar($code)) {
                throw new DomainException('Некорректное разрешение.');
            }
            $code = (string)$code;
            $entry = Permissions::byCode($code);
            if ($entry === null) {
                throw new DomainException('Неизвестное разрешение.');
            }
            if (!$entry['grantable']) {
                throw new DomainException('Административные полномочия выдаёт только системная роль администратора.');
            }
            $clean[$code] = true;
        }
        // Close under implicit dependencies: Auth::can() denies a permission
        // whose `requires` are missing, so store the effective set — after
        // reload the matrix shows those boxes checked, matching reality.
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach (array_keys($clean) as $code) {
                // Dependencies come from the code registry (src/Permissions.php),
                // not from user input, so they are trusted and always grantable.
                foreach (Permissions::requires($code) as $dep) {
                    if (!isset($clean[$dep])) {
                        $clean[$dep] = true;
                        $changed = true;
                    }
                }
            }
        }
        $codes = array_keys($clean);
        sort($codes);
        return $codes;
    }

    /** Replace the whole permission set of a role (inside a transaction). */
    private static function syncPermissions(int $roleId, array $codes): void
    {
        Db::run('DELETE FROM role_permissions WHERE role_id = ?', [$roleId]);
        if ($codes === []) {
            return;
        }
        $idByCode = [];
        $rows = Db::all('SELECT id, code FROM permissions');
        foreach ($rows as $row) {
            $idByCode[(string)$row['code']] = (int)$row['id'];
        }
        $pairs = [];
        foreach ($codes as $code) {
            if (isset($idByCode[$code])) {
                $pairs[] = [$roleId, $idByCode[$code]];
            }
        }
        if ($pairs !== []) {
            Db::insertMany('role_permissions', ['role_id', 'permission_id'], $pairs);
        }
    }

    /** Lock one role row for the duration of the transaction. */
    private static function lockRole(int $farmId, int $roleId): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT id, farm_id, code, name, description, is_system, is_active
               FROM roles WHERE id = ? AND farm_id = ? FOR UPDATE'
        );
        $stmt->execute([$roleId, $farmId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new DomainException('Роль не найдена.');
        }
        return $row;
    }

    /** Generated code: "r" + 8 hex chars; short enough for audit_log.user_role. */
    private static function generateCode(int $farmId): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = 'r' . bin2hex(random_bytes(4));
            $taken = Db::value(
                'SELECT id FROM roles WHERE farm_id = ? AND code = ? LIMIT 1',
                [$farmId, $code]
            );
            if ($taken === null) {
                return $code;
            }
        }
        throw new DomainException('Не удалось сформировать идентификатор роли. Повторите попытку.');
    }

    /** Deadlock / uniqueness race -> a friendly message; anything else propagates. */
    private static function rethrowDatabaseError(Throwable $e): void
    {
        if ($e instanceof PDOException) {
            $sqlState = $e->errorInfo[1] ?? null;
            if ($sqlState === 1213 || $sqlState === 1205) {
                throw new DomainException('Запись изменил другой пользователь. Повторите попытку.');
            }
            if ($sqlState === 1062) {
                // uq_role (code) or uq_role_name (name) fired.
                throw new DomainException('Роль с таким названием уже есть.');
            }
        }
        throw $e;
    }
}
