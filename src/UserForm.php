<?php
declare(strict_types=1);

/**
 * Admin user management (page: pages/users.php).
 *
 * Rules:
 * - passwords are only written (password_hash) and never read back, logged
 *   or displayed;
 * - login is unique across the WHOLE table (uq_login) — the uniqueness check
 *   is the only user query without a farm_id filter;
 * - every write runs in one transaction together with Audit::log();
 * - the farm must keep at least one active admin, and an admin cannot
 *   demote or deactivate themself. The check re-reads the active-admin set
 *   under FOR UPDATE (locked in a consistent order: admin set first, then
 *   the target row), so concurrent requests serialize instead of racing.
 */
final class UserForm
{
    public const PASSWORD_MIN_CHARS = 8;   // bcrypt cost is per-byte; the minimum is per user expectation
    public const PASSWORD_MAX_BYTES = 72;  // bcrypt silently ignores everything past byte 72 — reject instead

    /**
     * @param array<string, mixed> $input raw posted values
     * @param int $farmId the role must exist in this farm's roles table
     * @return array{errors: list<string>, values: array{login: string, full_name: string, role: string, password: string}}
     */
    public static function validateCreate(array $input, int $farmId): array
    {
        $errors = [];
        $login = trim((string)($input['login'] ?? ''));
        $fullName = trim((string)($input['full_name'] ?? ''));
        $role = trim((string)($input['role'] ?? ''));
        $password = (string)($input['password'] ?? '');

        if ($login === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,59}$/', $login)) {
            $errors[] = 'Логин: 3–60 символов: латинские буквы, цифры, точка, дефис и знак подчёркивания; начинается с латинской буквы или цифры.';
        }
        if ($fullName === '' || mb_strlen($fullName) > 150) {
            $errors[] = 'Укажите имя пользователя (до 150 символов).';
        }
        if (!in_array($role, Roles::assignableCodes($farmId), true)) {
            $errors[] = 'Выберите роль из списка.';
        }
        self::checkPassword($password, true, $errors);

        return [
            'errors' => $errors,
            'values' => ['login' => $login, 'full_name' => $fullName, 'role' => $role, 'password' => $password],
        ];
    }

    /**
     * Profile update: name is always submitted; role is submitted only when
     * the select is enabled (a disabled select posts nothing, so "absent"
     * means "leave unchanged"); an empty password means "keep the current one".
     *
     * @param array<string, mixed> $input raw posted values
     * @param int $farmId a posted role must belong to this farm (system roles + active custom roles)
     * @return array{errors: list<string>, values: array{full_name: string, role: ?string, password: ?string}}
     */
    public static function validateProfile(array $input, int $farmId): array
    {
        $errors = [];
        $fullName = trim((string)($input['full_name'] ?? ''));
        $role = array_key_exists('role', $input) && is_scalar($input['role'])
            ? trim((string)$input['role'])
            : null;
        if ($role === '') {
            $role = null;
        }
        $password = (string)($input['password'] ?? '');

        if ($fullName === '' || mb_strlen($fullName) > 150) {
            $errors[] = 'Укажите имя пользователя (до 150 символов).';
        }
        if ($role !== null && !in_array($role, Roles::assignableCodes($farmId), true)) {
            $errors[] = 'Выберите роль из списка.';
        }
        self::checkPassword($password, false, $errors);

        return [
            'errors' => $errors,
            'values' => [
                'full_name' => $fullName,
                'role' => $role,
                'password' => $password === '' ? null : $password,
            ],
        ];
    }

    private static function checkPassword(string $password, bool $required, array &$errors): void
    {
        if ($password === '') {
            if ($required) {
                $errors[] = 'Укажите пароль (минимум ' . self::PASSWORD_MIN_CHARS . ' символов).';
            }
            return;
        }
        if (mb_strlen($password) < self::PASSWORD_MIN_CHARS) {
            $errors[] = 'Пароль: минимум ' . self::PASSWORD_MIN_CHARS . ' символов.';
        }
        if (strlen($password) > self::PASSWORD_MAX_BYTES) {
            $errors[] = 'Пароль: не длиннее ' . self::PASSWORD_MAX_BYTES . ' байт — всё, что длиннее, было бы отброшено при хранении.';
        }
    }

    /**
     * @param array{login: string, full_name: string, role: string, password: string} $values
     * @throws DomainException with a Russian message when the user cannot be created
     */
    public static function create(int $farmId, array $values): int
    {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            // uq_login is table-global, so the pre-check deliberately has no farm filter.
            $taken = Db::value('SELECT 1 FROM users WHERE login = ? LIMIT 1', [$values['login']]);
            if ($taken !== null) {
                throw new DomainException('Такой логин уже занят.');
            }
            $id = Db::insert('users', [
                'farm_id' => $farmId,
                'login' => $values['login'],
                'pass_hash' => password_hash($values['password'], PASSWORD_DEFAULT),
                'full_name' => $values['full_name'],
                'role' => $values['role'],
                'active' => 1,
            ]);
            Audit::log('user', $id, 'create', [
                'login' => $values['login'],
                'full_name' => $values['full_name'],
                'role' => $values['role'],
                'role_name' => Roles::nameOf($farmId, $values['role']) ?? $values['role'],
            ]);
            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            $pdo->rollBack();
            // Lost the uniqueness race with another request: uq_login fired.
            if ($e instanceof PDOException && $e->getCode() === '23000') {
                throw new DomainException('Такой логин уже занят.');
            }
            throw $e;
        }
    }

    /**
     * Change full name and/or role and/or password of one farm user.
     *
     * @param array{full_name: string, role: ?string, password: ?string} $values
     * @throws DomainException with a Russian message when the change is forbidden
     */
    public static function updateProfile(int $farmId, int $userId, array $values): void
    {
        $actorId = (int)Auth::id();
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $adminIds = self::lockActiveAdmins($farmId);
            if ($actorId === 0 || !in_array($actorId, $adminIds, true)) {
                // The session was revalidated at request start, but this user
                // may have been deactivated mid-request by another admin.
                throw new DomainException('Ваш доступ изменился. Войдите заново.');
            }
            $user = self::lockUser($farmId, $userId);

            $newRole = $user['role'];
            if ($values['role'] !== null) {
                if ((int)$user['id'] === $actorId && $values['role'] !== $user['role']) {
                    throw new DomainException('Собственную роль изменить нельзя.');
                }
                if ($values['role'] !== $user['role']
                    && (int)$user['active'] === 1
                    && $user['role'] === 'admin'
                    && count($adminIds) <= 1
                ) {
                    throw new DomainException('В хозяйстве должен остаться хотя бы один активный администратор.');
                }
                $newRole = $values['role'];
            }

            $newHash = $user['pass_hash'];
            $touchFingerprint = false;
            if ($values['password'] !== null) {
                // Hash once: the same value is stored and (after a successful
                // commit) fingerprinted, so the admin's own session survives
                // when they change their password. A rollback must never leave
                // the session with a fingerprint of an unsaved hash.
                $newHash = password_hash($values['password'], PASSWORD_DEFAULT);
                if ((int)$user['id'] === $actorId) {
                    $touchFingerprint = true;
                }
            }

            $details = [];
            if ($newRole !== $user['role']) {
                $details['role'] = $newRole;
                $details['role_name'] = Roles::nameOf($farmId, $newRole) ?? $newRole;
            }
            if ($values['full_name'] !== $user['full_name']) {
                $details['full_name'] = $values['full_name'];
            }
            if ($values['password'] !== null) {
                $details['password_changed'] = true;
            }
            Db::run(
                'UPDATE users
                    SET full_name = ?, role = ?, pass_hash = ?
                  WHERE id = ? AND farm_id = ?',
                [
                    $values['full_name'],
                    $newRole,
                    $newHash,
                    $userId,
                    $farmId,
                ]
            );
            if ($details !== []) {
                Audit::log('user', $userId, 'update', $details);
            }
            $pdo->commit();
            // The new hash is persisted now — safe to refresh the actor's session.
            if ($touchFingerprint) {
                Auth::touchPasswordFingerprint($newHash);
            }
        } catch (Throwable $e) {
            $pdo->rollBack();
            self::rethrowDatabaseError($e);
        }
    }

    /**
     * Explicit activate / deactivate (no toggle: a repeated submit cannot
     * reverse the result).
     *
     * @throws DomainException with a Russian message when the change is forbidden
     */
    public static function setActive(int $farmId, int $userId, bool $active): void
    {
        $actorId = (int)Auth::id();
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $adminIds = self::lockActiveAdmins($farmId);
            if ($actorId === 0 || !in_array($actorId, $adminIds, true)) {
                throw new DomainException('Ваш доступ изменился. Войдите заново.');
            }
            $user = self::lockUser($farmId, $userId);
            if ((int)$user['active'] === (int)($active ? 1 : 0)) {
                throw new DomainException($active ? 'Пользователь уже активен.' : 'Пользователь уже неактивен.');
            }
            if ($active === false && (int)$user['id'] === $actorId) {
                throw new DomainException('Нельзя отключить собственную учётную запись.');
            }
            if ($active === false
                && (int)$user['active'] === 1
                && $user['role'] === 'admin'
                && count($adminIds) <= 1
            ) {
                throw new DomainException('В хозяйстве должен остаться хотя бы один активный администратор.');
            }
            Db::run(
                'UPDATE users SET active = ? WHERE id = ? AND farm_id = ?',
                [$active ? 1 : 0, $userId, $farmId]
            );
            Audit::log('user', $userId, 'update', ['active' => $active ? 1 : 0]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            self::rethrowDatabaseError($e);
        }
    }

    /**
     * Lock the farm's active admins and return their ids. All user writes
     * lock in this order (admin set first, target row second), so concurrent
     * requests queue up instead of deadlocking.
     *
     * @return list<int>
     */
    private static function lockActiveAdmins(int $farmId): array
    {
        $rows = Db::all(
            "SELECT id FROM users
              WHERE farm_id = ? AND role = 'admin' AND active = 1
              ORDER BY id
              FOR UPDATE",
            [$farmId]
        );
        return array_map(static fn (array $r): int => (int)$r['id'], $rows);
    }

    /**
     * @return array<string, mixed> the locked row (PDO associative fetch)
     * @throws DomainException if the user is gone (page already 404'd, this is the race fallback)
     */
    private static function lockUser(int $farmId, int $userId): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT id, farm_id, login, full_name, role, active, pass_hash
               FROM users WHERE id = ? AND farm_id = ? FOR UPDATE'
        );
        $stmt->execute([$userId, $farmId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new DomainException('Пользователь не найден.');
        }
        return $row;
    }

    /** Deadlock / lock-wait timeout -> a friendly message; anything else propagates. */
    private static function rethrowDatabaseError(Throwable $e): void
    {
        if ($e instanceof PDOException && in_array($e->errorInfo[1] ?? null, [1213, 1205], true)) {
            throw new DomainException('Запись изменил другой пользователь. Повторите попытку.');
        }
        throw $e;
    }
}
