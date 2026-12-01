<?php
declare(strict_types=1);

/**
 * QA harness for the BoviID local Docker stack (project "boviid-qa").
 * Runs on the host PHP; talks to the app over HTTP and to MariaDB through
 * `docker compose -p boviid-qa exec`. Refuses any non-local base URL.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
mb_internal_encoding('UTF-8');

const QA_PROJECT = 'boviid-qa';
const QA_BASE_REQUIRED = 'http://127.0.0.1:8080';

function qa_base(): string
{
    $base = getenv('QA_BASE') ?: QA_BASE_REQUIRED;
    if ($base !== QA_BASE_REQUIRED) {
        fwrite(STDERR, "QA: only the local Docker stack at " . QA_BASE_REQUIRED . " is allowed (got: $base). Aborting.\n");
        exit(2);
    }
    return $base;
}

/** Run a command without a shell, return [exitCode, stdout]. */
function qa_proc(array $cmd, string $stdin = '', int $timeout = 120): array
{
    $process = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        return [127, ''];
    }
    if ($stdin !== '') {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0 && $stderr !== '') {
        // Keep stderr for diagnostics only; never echo credentials.
        error_log("qa_proc {$cmd[0]}: $stderr");
    }
    return [$code, $stdout];
}

/** Run one SQL statement (or a batch) in the container database. Returns TSV rows. */
function qa_sql(string $sql, string $dbName = 'boviid'): array
{
    [$code, $out] = qa_proc([
        'docker', 'compose', '-p', QA_PROJECT, 'exec', '-T', 'db',
        'sh', '-c', 'mysql -uboviid -p"$MYSQL_PASSWORD" "$1" -N -B -e "$2"',
        'sh', $dbName, $sql,
    ]);
    if ($code !== 0) {
        throw new RuntimeException('QA SQL failed (exit ' . $code . '): ' . substr($sql, 0, 120));
    }
    $rows = [];
    foreach (explode("\n", rtrim($out, "\n")) as $line) {
        if ($line === '') {
            continue;
        }
        $rows[] = explode("\t", $line);
    }
    return $rows;
}

/** One scalar value from a single-cell result. */
function qa_sql_value(string $sql, string $dbName = 'boviid'): ?string
{
    $rows = qa_sql($sql, $dbName);
    return $rows === [] || $rows[0] === [] ? null : $rows[0][0];
}

/** Run PHP code inside the web container (bootstrap already wired to the DB). */
function qa_app_php(string $code): string
{
    $full = "<?php\nrequire '/var/www/html/src/bootstrap.php';\n" . $code;
    [$outText, $stdout] = qa_proc(
        ['docker', 'compose', '-p', QA_PROJECT, 'exec', '-T', 'web', 'php'],
        $full,
        120
    );
    return trim($stdout);
}

function qa_stack_is_up(string $base): bool
{
    $resp = @file_get_contents($base . '/pages/login.php', false, stream_context_create([
        'http' => ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 5],
    ]));
    return $resp !== false;
}

/** Minimal HTTP client backed by the curl binary (the host PHP 8.5 http
 *  stream wrapper returns false for responses to requests that carry a
 *  Cookie header, so it is not used). One cookie jar per client session. */
final class QaClient
{
    private string $base;
    private string $jar;
    public string $lastStatus = '';
    public string $lastBody = '';
    public string $lastLocation = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'qajar');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    public function request(string $method, string $path, ?array $post = null, array $headers = []): bool
    {
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        $bodyFile = (string)tempnam(sys_get_temp_dir(), 'qab');
        $headFile = (string)tempnam(sys_get_temp_dir(), 'qah');
        $cmd = [
            'curl', '-s', '-S', '--max-time', '60',
            '-o', $bodyFile, '-D', $headFile,
            '-b', $this->jar, '-c', $this->jar,
            '-A', 'boviid-qa/1.0',
            '-w', '%{http_code}',
        ];
        foreach ($headers as $name => $value) {
            $cmd[] = '-H';
            $cmd[] = $name . ': ' . $value;
        }
        if ($post !== null) {
            $cmd[] = '-X';
            $cmd[] = 'POST';
            $cmd[] = '--data';
            $cmd[] = http_build_query($post, '', '&');
            $cmd[] = '-H';
            $cmd[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $cmd[] = $this->base . $path;
        // The Docker Desktop port proxy drops bursts of rapid connections;
        // retry briefly instead of failing the check.
        $code = 1;
        $statusOut = '';
        for ($attempt = 0; $attempt < 4; $attempt++) {
            [$code, $statusOut] = qa_proc($cmd);
            if ($code === 0 && trim($statusOut) !== '000') {
                break;
            }
            usleep(750_000);
        }
        $this->lastStatus = trim($statusOut);
        $this->lastBody = (string)@file_get_contents($bodyFile);
        $this->lastLocation = '';
        foreach (file($headFile) ?: [] as $line) {
            $line = rtrim($line, "\r\n");
            if (stripos($line, 'Location:') === 0) {
                $this->lastLocation = trim(substr($line, 9));
            }
        }
        @unlink($bodyFile);
        @unlink($headFile);
        // Small pause between requests to keep the port proxy healthy.
        usleep(25_000);
        return $code === 0;
    }

    public function get(string $path): bool
    {
        return $this->request('GET', $path);
    }

    public function post(string $path, array $post, array $headers = []): bool
    {
        return $this->request('POST', $path, $post, $headers);
    }

    /** GET with extra headers (e.g. the X-CSRF-Token for the import API). */
    public function getWithHeaders(string $path, array $headers): bool
    {
        return $this->request('GET', $path, null, $headers);
    }

    public function csrfFrom(string $html): ?string
    {
        return preg_match('/name="csrf" value="([^"]+)"/', $html, $m) ? $m[1] : null;
    }

    /** Log in; true when the app redirects to a post-login page. */
    public function login(string $login, string $password): bool
    {
        if (!$this->get('/pages/login.php')) {
            return false;
        }
        $token = $this->csrfFrom($this->lastBody);
        if ($token === null) {
            return false;
        }
        $this->post('/pages/login.php', ['csrf' => $token, 'login' => $login, 'password' => $password]);
        return $this->lastStatus === '302';
    }

    /** Fresh login for a role; returns a logged-in client or null. */
    public static function asRole(string $base, string $role): ?self
    {
        $logins = ['admin' => 'admin', 'zootech' => 'zootech', 'vet' => 'vet', 'operator' => 'operator', 'manager' => 'manager'];
        $passwords = ['admin' => 'admin123', 'zootech' => 'zoo123', 'vet' => 'vet123', 'operator' => 'op123', 'manager' => 'man123'];
        if (!isset($logins[$role])) {
            return null;
        }
        $client = new self($base);
        return $client->login($logins[$role], $passwords[$role]) ? $client : null;
    }
}

final class QA
{
    public static int $pass = 0;
    public static int $fail = 0;
    /** @var list<string> */
    public static array $failures = [];

    public static function check(bool $cond, string $what): void
    {
        if ($cond) {
            self::$pass++;
            echo "  ok   $what\n";
        } else {
            self::$fail++;
            self::$failures[] = $what;
            echo "  FAIL $what\n";
        }
    }

    public static function section(string $title): void
    {
        echo "-- $title\n";
    }
}

/** Synthetic test farm: creates its own data, cleans it up, markers only. */
final class QaFarm
{
    /** @var array<string, int> */
    public array $ids = [];

    public function setup(): void
    {
        $this->cleanup();

        qa_sql("INSERT INTO farms (name) VALUES ('QA-Ферма-2')");
        $this->ids['farm2'] = (int)qa_sql_value('SELECT MAX(id) FROM farms');

        qa_sql("INSERT INTO herd_groups (farm_id, name, kind, sort_order) VALUES
               (1, 'QA-Группа-А', 'dairy', 900),
               (1, 'QA-Группа-Б', 'dairy', 901)");
        $rows = qa_sql("SELECT id FROM herd_groups WHERE farm_id = 1 AND name IN ('QA-Группа-А','QA-Группа-Б') ORDER BY name");
        $this->ids['groupA'] = (int)$rows[0][0];
        $this->ids['groupB'] = (int)$rows[1][0];

        // Milking cow (all event forms), male cow (treatment OK, milk not),
        // young cow (dates before birth), disposed cow (disposal form).
        $this->ids['milkCow'] = $this->addAnimal('milkCow', 1, 'QA-Корова-Молоко', 'KZT999000001', 999000001, 'F', 'in_herd', '2022-01-10', $this->ids['groupA']);
        $this->ids['maleCow'] = $this->addAnimal('maleCow', 1, 'QA-Бык-Молоко', 'KZT999000002', 999000002, 'M', 'in_herd', '2021-05-01', null);
        $this->ids['youngCow'] = $this->addAnimal('youngCow', 1, 'QA-Телка-Молодая', 'KZT999000003', 999000003, 'F', 'in_herd', '2025-06-01', null);
        $this->ids['disposeCow'] = $this->addAnimal('disposeCow', 1, 'QA-Корова-Выбытие', 'KZT999000004', 999000004, 'F', 'in_herd', '2021-11-05', $this->ids['groupA']);
        $this->ids['moveCow'] = $this->addAnimal('moveCow', 1, 'QA-Корова-Переезд', 'KZT999000005', 999000005, 'F', 'in_herd', '2021-03-20', $this->ids['groupA']);
        // Second copies for the backdated-event tests (the form loop consumes the first ones).
        $this->ids['moveCow2'] = $this->addAnimal('moveCow2', 1, 'QA-Корова-Переезд2', 'KZT999000007', 999000007, 'F', 'in_herd', '2021-04-15', $this->ids['groupA']);
        $this->ids['disposeCow2'] = $this->addAnimal('disposeCow2', 1, 'QA-Корова-Выбытие2', 'KZT999000008', 999000008, 'F', 'in_herd', '2021-12-01', $this->ids['groupA']);
        // Animal of another farm: must be unreachable by id from farm 1.
        $this->ids['otherFarm'] = $this->addAnimal('otherFarm', $this->ids['farm2'], 'QA-Чужая-Корова', 'KZT999000006', 999000006, 'F', 'in_herd', '2022-02-02', null);
    }

    private function addAnimal(string $key, int $farmId, string $name, string $inzh, int $invNo, ?string $sex, string $status, string $birth, ?int $groupId): int
    {
        qa_sql(
            "INSERT INTO animals (farm_id, inzh, inv_no, name, sex, birth_date, status, group_id, origin_type)
             VALUES ($farmId, '$inzh', $invNo, '" . str_replace("'", "''", $name) . "', "
            . ($sex === null ? 'NULL' : "'$sex'") . ", '$birth', '$status', "
            . ($groupId === null ? 'NULL' : $groupId) . ", 'unknown')"
        );
        return (int)qa_sql_value("SELECT MAX(id) FROM animals WHERE inzh = '$inzh'");
    }

    /** Wipe everything this fixture created (and any leftovers from a crashed run). */
    public function cleanup(): void
    {
        $ids = qa_sql("SELECT id FROM animals WHERE inzh LIKE 'KZT999%' OR name LIKE 'QA-К%' OR name LIKE 'QA-Ч%' OR name LIKE 'QA-Телка%'");
        if ($ids !== []) {
            $list = implode(',', array_map(static fn (array $r) => (int)$r[0], $ids));
            foreach (['milk_tests', 'calvings', 'inseminations', 'vet_cases', 'vet_procedures', 'movements', 'disposals'] as $table) {
                qa_sql("DELETE FROM $table WHERE animal_id IN ($list)");
            }
            qa_sql("DELETE FROM audit_log WHERE animal_id IN ($list) OR farm_id = (SELECT id FROM farms WHERE name = 'QA-Ферма-2')");
            qa_sql("DELETE FROM animals WHERE id IN ($list)");
        }
        qa_sql("DELETE FROM herd_groups WHERE farm_id = 1 AND name IN ('QA-Группа-А','QA-Группа-Б')");
        qa_sql("DELETE FROM farms WHERE name = 'QA-Ферма-2'");
    }
}

/** PHP errors must never leak to the UI (all 200/4xx HTML answers). */
function qa_no_php_errors(string $body): bool
{
    foreach (['PHP Warning', 'PHP Fatal', 'PHP Parse', 'PHP Notice', 'PHP Deprecated', 'Warning:', 'Fatal error:', 'Parse error:', 'Deprecated:'] as $needle) {
        if (str_contains($body, $needle)) {
            return false;
        }
    }
    return true;
}
