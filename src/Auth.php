<?php
declare(strict_types=1);

/**
 * Session authentication and permission checks — the single source of access
 * rules. Pages and API endpoints decide via can()/canView()/canEdit(), never
 * via scattered role arrays.
 *
 * Two kinds of roles (table `roles`, see src/Roles.php):
 *  - system  (is_system = 1): the five built-in roles from AGENTS.md
 *            (admin, zootech, vet, operator, manager). Read-only in the UI:
 *            their permissions are fixed by migration and never editable;
 *  - custom  (is_system = 0): created by the administrator in
 *            pages/roles.php with an explicit permission matrix.
 *
 * Effective permissions are read from `role_permissions` ON EVERY REQUEST
 * (one query, per-request cache only — never stored in the session), so a
 * changed role, a disabled role or a reassigned user takes effect on the
 * very next request. A disabled role yields NO permissions at all (fail
 * closed).
 *
 * Permission codes come from src/Permissions.php. Auth::can() also enforces
 * the registry's implicit `requires` (e.g. adding an event needs the
 * passport view), so a dependency can never be forgotten server-side.
 *
 * Legacy helpers kept for all existing call sites:
 *  - canView(section)  maps a view section key to permission(s); the "health"
 *                      umbrella passes when EITHER treatments.view or
 *                      vaccinations.view is granted (VIEW_ANY);
 *  - canEdit(entity)   maps an edit entity key to one create permission.
 */
final class Auth
{
    /** Built-in system role codes (kept for compatibility). */
    public const ROLES = ['admin', 'zootech', 'vet', 'operator', 'manager'];

    /** View section key => permission code(s). */
    private const VIEW = [
        'today'        => ['today.view'],
        'report'       => ['reports.view'],
        'dashboard'    => ['herd.view'],
        'analytics'    => ['analytics.view'],
        'qr'           => ['qr.view'],
        'animals'      => ['animals.view'],
        'passport'     => ['passport.view'],
        'insemination' => ['inseminations.view'],
        'calving'      => ['calvings.view'],
        'milk_tests'   => ['milk_tests.view'],
        'treatments'   => ['treatments.view'],
        'vaccinations' => ['vaccinations.view'],
        // Umbrella section: ANY of the two is enough (report, legacy callers).
        'health'       => ['treatments.view', 'vaccinations.view'],
        'movements'    => ['movements.view'],
        'disposal'     => ['disposals.view'],
        'audit'        => ['audit.view'],
        'import'       => ['import.use'],
    ];

    /** Sections where ANY listed permission is enough instead of ALL. */
    private const VIEW_ANY = ['health'];

    /** Edit entity key => create permission. */
    private const EDIT = [
        'insemination' => 'inseminations.create',
        'calving'      => 'calvings.create',
        'milk_test'    => 'milk_tests.create',
        'treatment'    => 'treatments.create',
        'vaccination'  => 'vaccinations.create',
        'movement'     => 'movements.create',
        'disposal'     => 'disposals.create',
        'user'         => 'users.view',
        'import'       => 'import.use',
    ];

    /**
     * HistoryChecker gap code => view sections the user must see to read the
     * gap: a message reveals the data of every listed section. Unknown codes
     * are hidden (fail closed).
     */
    private const GAP_SECTIONS = [
        'NO_MILK_TEST_MONTH'      => ['milk_tests'],
        'CALVING_NO_INSEMINATION' => ['calving', 'insemination'],
        'PREGNANT_NO_CALVING'     => ['insemination', 'calving'],
        'NO_ORIGIN'               => ['passport'],
        'VET_UNMATCHED'           => ['treatments'],
        'INVALID_INZH'            => ['passport'],
    ];

    /** Per-request cache of the revalidated session user. */
    private static ?array $cachedUser = null;
    private static bool $userResolved = false;

    /** Per-request permission set: code => true. Never written to the session. */
    private static ?array $permissions = null;

    /**
     * The current user, revalidated against the database once per request.
     * A deactivated account, a changed role, a moved farm or a password reset
     * elsewhere therefore takes effect on the user's very next request, not
     * only after re-login.
     */
    public static function user(): ?array
    {
        if (self::$userResolved) {
            return self::$cachedUser;
        }
        self::$userResolved = true;

        $sessionUser = $_SESSION['user'] ?? null;
        if (!is_array($sessionUser) || !isset($sessionUser['id'])) {
            return self::$cachedUser = null;
        }

        // INNER JOIN on roles: the composite FK (farm_id, role) guarantees the
        // row once db/migrate_rbac.sql has run (run it BEFORE deploying code).
        $row = Db::one(
            'SELECT u.id, u.farm_id, u.login, u.pass_hash, u.full_name, u.role, u.active,
                    r.name AS role_name
               FROM users u
               JOIN roles r ON r.farm_id = u.farm_id AND r.code = u.role
              WHERE u.id = ? LIMIT 1',
            [(int)$sessionUser['id']]
        );
        // Fingerprint of the pass_hash stored at login: a password changed
        // elsewhere invalidates all other sessions of that user.
        $fingerprintOk = $row !== null
            && is_string($sessionUser['hash_fingerprint'] ?? null)
            && hash_equals($sessionUser['hash_fingerprint'], hash('sha256', $row['pass_hash']));

        if ($row === null
            || (int)$row['active'] !== 1
            || (int)$row['farm_id'] !== (int)($sessionUser['farm_id'] ?? 0)
            || !$fingerprintOk
        ) {
            self::clearAuth();
            return self::$cachedUser = null;
        }

        self::$cachedUser = self::sessionUser($row);
        $_SESSION['user'] = self::$cachedUser;
        return self::$cachedUser;
    }

    public static function id(): ?int
    {
        $user = self::user();
        return $user === null ? null : (int)$user['id'];
    }

    public static function role(): ?string
    {
        $user = self::user();
        return $user === null ? null : $user['role'];
    }

    public static function attempt(string $login, string $password): bool
    {
        $row = Db::one(
            'SELECT u.id, u.farm_id, u.login, u.pass_hash, u.full_name, u.role,
                    r.name AS role_name
               FROM users u
               JOIN roles r ON r.farm_id = u.farm_id AND r.code = u.role
              WHERE u.login = ? AND u.active = 1 LIMIT 1',
            [$login]
        );
        if ($row === null || !password_verify($password, $row['pass_hash'])) {
            return false;
        }
        session_regenerate_id(true);
        $_SESSION['user'] = self::sessionUser($row);
        self::$userResolved = true;
        self::$cachedUser = $_SESSION['user'];
        self::$permissions = null;
        return true;
    }

    /**
     * Drop the auth data without destroying the session: the rest of this
     * request (the login page still has to render a working CSRF token)
     * keeps a live session, but on a fresh id.
     */
    private static function clearAuth(): void
    {
        unset($_SESSION['user']);
        self::$permissions = null;
        // Fresh session id, but never after output started (the login page
        // that follows must still render a working CSRF token).
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
    }

    /** @param array{id: int, farm_id: int, login: string, pass_hash: string, full_name: string, role: string, role_name?: string} $row */
    private static function sessionUser(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'farm_id' => (int)$row['farm_id'],
            'login' => $row['login'],
            'full_name' => $row['full_name'],
            'role' => $row['role'],
            'role_name' => $row['role_name'] ?? null,
            'hash_fingerprint' => hash('sha256', $row['pass_hash']),
        ];
    }

    /**
     * Call right after changing the CURRENT user's own password in this
     * request, so their own session survives the next revalidation.
     */
    public static function touchPasswordFingerprint(string $passHash): void
    {
        $user = self::user();
        if ($user === null) {
            return;
        }
        $user['hash_fingerprint'] = hash('sha256', $passHash);
        $_SESSION['user'] = $user;
        self::$cachedUser = $user;
    }

    public static function logout(): void
    {
        self::$userResolved = true;
        self::$cachedUser = null;
        self::$permissions = null;
        $_SESSION = [];
        // Expire the session cookie (ini_get is disabled on the hosting).
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        session_destroy();
    }

    /**
     * The effective permission set of the current user, read from the DB on
     * every request (fresh: a changed or disabled role applies immediately).
     * A role with is_active = 0 yields an empty set — disabled roles keep no
     * access to anything (fail closed).
     *
     * @return array<string, true>
     */
    private static function permissions(): array
    {
        if (self::$permissions !== null) {
            return self::$permissions;
        }
        self::$permissions = [];
        $user = self::user();
        if ($user !== null) {
            $rows = Db::all(
                'SELECT p.code
                   FROM role_permissions rp
                   JOIN permissions p ON p.id = rp.permission_id
                   JOIN roles r ON r.id = rp.role_id
                  WHERE r.farm_id = ? AND r.code = ? AND r.is_active = 1',
                [(int)$user['farm_id'], (string)$user['role']]
            );
            foreach ($rows as $row) {
                self::$permissions[(string)$row['code']] = true;
            }
        }
        return self::$permissions;
    }

    /**
     * The core server-side check: does the current user hold this permission?
     * Unknown permissions and missing implicit dependencies are denied.
     */
    public static function can(string $permission): bool
    {
        $granted = self::permissions();
        if (!isset($granted[$permission])) {
            return false;
        }
        // Implicit dependencies declared in src/Permissions.php, e.g. every
        // "add event" permission needs passport.view (the form shows the
        // animal's identifiers), enforced here so it can never be forgotten.
        foreach (Permissions::requires($permission) as $required) {
            if (!isset($granted[$required])) {
                return false;
            }
        }
        return true;
    }

    public static function canView(string $section): bool
    {
        $perms = self::VIEW[$section] ?? null;
        if ($perms === null) {
            return false; // unknown section: fail closed
        }
        if (in_array($section, self::VIEW_ANY, true)) {
            foreach ($perms as $perm) {
                if (self::can($perm)) {
                    return true;
                }
            }
            return false;
        }
        foreach ($perms as $perm) {
            if (!self::can($perm)) {
                return false;
            }
        }
        return true;
    }

    /** May the current user see a "Полнота истории" gap with this code? */
    public static function canViewGap(string $code): bool
    {
        if (!isset(self::GAP_SECTIONS[$code])) {
            return false; // unknown rule code: fail closed
        }
        foreach (self::GAP_SECTIONS[$code] as $section) {
            if (!self::canView($section)) {
                return false;
            }
        }
        return true;
    }

    public static function canEdit(string $entity): bool
    {
        $perm = self::EDIT[$entity] ?? null;
        return $perm !== null && self::can($perm);
    }

    /** Page guard: redirect to login page. */
    public static function requireLogin(): void
    {
        if (self::user() === null) {
            redirect('pages/login.php');
        }
    }

    /** API guard: 401 JSON. */
    public static function requireLoginJson(): void
    {
        if (self::user() === null) {
            json_err('Требуется вход', 401);
        }
    }

    public static function requireRole(string ...$roles): void
    {
        if (!in_array(self::role(), $roles, true)) {
            http_response_code(403);
            exit('403 Forbidden');
        }
    }

    /** Page guard: HTTP 403 unless the permission is granted. */
    public static function requirePermission(string $permission): void
    {
        if (!self::can($permission)) {
            http_response_code(403);
            exit('403 Forbidden');
        }
    }

    /** Page guard: HTTP 403 if the current user may not view the section. */
    public static function requireView(string $section): void
    {
        if (!self::canView($section)) {
            http_response_code(403);
            exit('403 Forbidden');
        }
    }

    /**
     * Landing page for logged-in users (login redirect, index.php, brand link):
     * the first section the user may actually open, otherwise a page that
     * explains that no section is assigned yet.
     */
    public static function homePath(): string
    {
        $candidates = [
            ['dashboard', 'pages/dashboard.php'],
            ['animals', 'pages/passport.php'],
            ['today', 'pages/today.php'],
            ['report', 'pages/report.php'],
            ['qr', 'pages/qr.php'],
        ];
        foreach ($candidates as [$section, $path]) {
            if (self::canView($section)) {
                return $path;
            }
        }
        return 'pages/no_access.php';
    }
}
