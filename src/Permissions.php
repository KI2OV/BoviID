<?php
declare(strict_types=1);

/**
 * Central permission registry (single source of truth for permission codes).
 *
 * Codes live here, in code; the `permissions` table is seeded from this list
 * by db/schema.sql and db/migrate_rbac.sql and only carries the rows that
 * role_permissions references. The admin UI offers ONLY codes from this list —
 * a user can never invent a technical permission code through the interface.
 *
 * Each entry:
 *  - code       stable identifier checked by Auth::can(), e.g. "inseminations.create";
 *  - module     group in the permission matrix (see MODULES);
 *  - name       Russian label shown to the administrator;
 *  - hint       short clarification under the label;
 *  - grantable  false for admin rights: only the built-in admin role has them
 *               (custom roles must never gain user/role management);
 *  - dangerous  the UI shows a warning before granting;
 *  - requires   implicit dependencies enforced server-side in Auth::can():
 *               e.g. adding an event shows the animal's identifiers, so the
 *               create permission silently needs the passport view as well.
 */
final class Permissions
{
    /** Module code => Russian label, in matrix order. */
    public const MODULES = [
        'animals'      => 'Животные и паспорт',
        'inseminations' => 'Осеменение',
        'calvings'     => 'Отёлы',
        'milk_tests'   => 'Контрольная дойка',
        'treatments'   => 'Ветеринария — лечение',
        'vaccinations' => 'Ветеринария — вакцинации',
        'movements'    => 'Перемещения',
        'disposals'    => 'Выбытие',
        'analytics'    => 'Обзор, отчётность и журнал',
        'qr'           => 'QR-бирки',
        'import'       => 'Импорт',
        'admin'        => 'Администрирование',
    ];

    /**
     * The whole registry. Order inside a module is the display order.
     *
     * @var list<array{code: string, module: string, name: string, hint: string,
     *                 grantable: bool, dangerous: bool, requires: list<string>}>
     */
    public const ALL = [
        // ---- animals & passport
        ['code' => 'animals.view', 'module' => 'animals', 'name' => 'Просмотр списка животных',
         'hint' => 'Поиск и фильтры списка', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'passport.view', 'module' => 'animals', 'name' => 'Просмотр паспорта животного',
         'hint' => 'Карточка животного и его вкладки', 'grantable' => true, 'dangerous' => false, 'requires' => []],

        // ---- insemination
        ['code' => 'inseminations.view', 'module' => 'inseminations', 'name' => 'Просмотр осеменений',
         'hint' => 'История осеменений и УЗИ', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'inseminations.create', 'module' => 'inseminations', 'name' => 'Добавление осеменений',
         'hint' => 'Регистрация новых осеменений', 'grantable' => true, 'dangerous' => false, 'requires' => ['passport.view']],

        // ---- calvings
        ['code' => 'calvings.view', 'module' => 'calvings', 'name' => 'Просмотр отёлов',
         'hint' => 'История отёлов в паспорте', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'calvings.create', 'module' => 'calvings', 'name' => 'Добавление отёлов',
         'hint' => 'Регистрация отёлов', 'grantable' => true, 'dangerous' => false, 'requires' => ['passport.view']],

        // ---- milk tests
        ['code' => 'milk_tests.view', 'module' => 'milk_tests', 'name' => 'Просмотр контрольной дойки',
         'hint' => 'Таблица, график и сводка по лактациям', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'milk_tests.create', 'module' => 'milk_tests', 'name' => 'Добавление контрольной дойки',
         'hint' => 'Внесение результатов дойки', 'grantable' => true, 'dangerous' => false, 'requires' => ['passport.view']],

        // ---- treatments (vet journal)
        ['code' => 'treatments.view', 'module' => 'treatments', 'name' => 'Просмотр истории лечения',
         'hint' => 'Ветжурнал животного', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'treatments.create', 'module' => 'treatments', 'name' => 'Добавление лечения',
         'hint' => 'Записи в ветжурнал', 'grantable' => true, 'dangerous' => false, 'requires' => ['passport.view']],

        // ---- vaccinations / procedures
        ['code' => 'vaccinations.view', 'module' => 'vaccinations', 'name' => 'Просмотр вакцинаций',
         'hint' => 'Вакцинации и обработки', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'vaccinations.create', 'module' => 'vaccinations', 'name' => 'Добавление вакцинаций',
         'hint' => 'Регистрация вакцинаций и обработок', 'grantable' => true, 'dangerous' => false, 'requires' => ['passport.view']],

        // ---- movements
        ['code' => 'movements.view', 'module' => 'movements', 'name' => 'Просмотр перемещений',
         'hint' => 'История переводов между группами', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'movements.create', 'module' => 'movements', 'name' => 'Добавление перемещений',
         'hint' => 'Перевод животных между группами', 'grantable' => true, 'dangerous' => false, 'requires' => ['passport.view']],

        // ---- disposal
        ['code' => 'disposals.view', 'module' => 'disposals', 'name' => 'Просмотр выбытия',
         'hint' => 'Записи о продаже, выбраковке, падеже', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'disposals.create', 'module' => 'disposals', 'name' => 'Оформление выбытия',
         'hint' => 'Смена статуса животного на выбывшее', 'grantable' => true, 'dangerous' => false, 'requires' => ['passport.view']],

        // ---- analytics & reporting
        ['code' => 'herd.view', 'module' => 'analytics', 'name' => 'Просмотр обзора стада',
         'hint' => 'Численность по группам, статистика хозяйства', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'analytics.view', 'module' => 'analytics', 'name' => 'Просмотр аналитики',
         'hint' => 'Сигналы по удою и клеточному показателю', 'grantable' => true, 'dangerous' => false, 'requires' => ['milk_tests.view']],
        ['code' => 'reports.view', 'module' => 'analytics', 'name' => 'Просмотр отчётов',
         'hint' => 'Отчёт за период', 'grantable' => true, 'dangerous' => false, 'requires' => []],
        ['code' => 'today.view', 'module' => 'analytics', 'name' => 'Просмотр «Дел на сегодня»',
         'hint' => 'Животные, требующие действий к текущему дню', 'grantable' => true, 'dangerous' => false, 'requires' => ['animals.view']],
        ['code' => 'audit.view', 'module' => 'analytics', 'name' => 'Просмотр журнала изменений',
         'hint' => 'Кто и что менял в паспорте', 'grantable' => true, 'dangerous' => false, 'requires' => []],

        // ---- QR tags
        ['code' => 'qr.view', 'module' => 'qr', 'name' => 'Просмотр и печать QR-бирок',
         'hint' => 'Лист с QR-кодами, инв. № и ИНЖ', 'grantable' => true, 'dangerous' => false, 'requires' => ['animals.view']],

        // ---- import
        ['code' => 'import.use', 'module' => 'import', 'name' => 'Импорт данных Excel',
         'hint' => 'Загрузка и замена данных паспортов животных', 'grantable' => true, 'dangerous' => true, 'requires' => []],

        // ---- administration: NOT grantable to custom roles, ever
        ['code' => 'users.view', 'module' => 'admin', 'name' => 'Просмотр пользователей',
         'hint' => 'Список учётных записей', 'grantable' => false, 'dangerous' => false, 'requires' => []],
        ['code' => 'users.create', 'module' => 'admin', 'name' => 'Создание пользователей',
         'hint' => 'Новые учётные записи', 'grantable' => false, 'dangerous' => false, 'requires' => []],
        ['code' => 'users.edit', 'module' => 'admin', 'name' => 'Редактирование пользователей',
         'hint' => 'Имя, роль и пароль сотрудников', 'grantable' => false, 'dangerous' => false, 'requires' => []],
        ['code' => 'users.block', 'module' => 'admin', 'name' => 'Блокировка пользователей',
         'hint' => 'Деактивация и активация учётных записей', 'grantable' => false, 'dangerous' => false, 'requires' => []],
        ['code' => 'roles.manage', 'module' => 'admin', 'name' => 'Управление ролями',
         'hint' => 'Создание и изменение ролей и полномочий', 'grantable' => false, 'dangerous' => false, 'requires' => []],
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $index = null;

    /** @return array<string, array<string, mixed>> code => entry */
    private static function index(): array
    {
        if (self::$index === null) {
            self::$index = [];
            foreach (self::ALL as $entry) {
                self::$index[$entry['code']] = $entry;
            }
        }
        return self::$index;
    }

    /** Entry for one code, or null when the code is unknown. */
    public static function byCode(string $code): ?array
    {
        return self::index()[$code] ?? null;
    }

    public static function exists(string $code): bool
    {
        return isset(self::index()[$code]);
    }

    /** May a custom (non-system) role be granted this code? */
    public static function isGrantable(string $code): bool
    {
        $entry = self::byCode($code);
        return $entry !== null && $entry['grantable'];
    }

    /** Implicit dependencies of a permission (empty for most). */
    public static function requires(string $code): array
    {
        $entry = self::byCode($code);
        return $entry['requires'];
    }

    /**
     * Permission codes of one module, in registry order.
     *
     * @return list<array<string, mixed>>
     */
    public static function byModule(string $module): array
    {
        $out = [];
        foreach (self::ALL as $entry) {
            if ($entry['module'] === $module) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /** Every code in the registry. @return list<string> */
    public static function codes(): array
    {
        return array_map(static fn (array $entry): string => $entry['code'], self::ALL);
    }
}
