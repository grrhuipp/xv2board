<?php
/** Standalone safety tests; no vendor, real .env, database or Redis is accessed. */
declare(strict_types=1);

require __DIR__ . '/upgrade-helper.php';
require __DIR__ . '/test-route-verification.php';

use JiuxiangUpgrade\UpgradeFailure;
use function JiuxiangUpgrade\backupDatabase;
use function JiuxiangUpgrade\backupInventory;
use function JiuxiangUpgrade\effectiveEncryption;
use function JiuxiangUpgrade\encryptionWithEnvironment;
use function JiuxiangUpgrade\installedPackageSatisfies;
use function JiuxiangUpgrade\appPrefix;
use function JiuxiangUpgrade\assertSameAppSettings;
use function JiuxiangUpgrade\assertSameDatabase;
use function JiuxiangUpgrade\assertStandardCachePath;
use function JiuxiangUpgrade\checkSettingsSnapshot;
use function JiuxiangUpgrade\fixSchema;
use function JiuxiangUpgrade\migrationNames;
use function JiuxiangUpgrade\newOutputPath;
use function JiuxiangUpgrade\readJson;
use function JiuxiangUpgrade\run;
use function JiuxiangUpgrade\writeSnapshot;
use function JiuxiangUpgrade\schemaDifference;
use function JiuxiangUpgrade\versionSatisfies;

$assertions = 0;
function check(bool $value, string $description): void
{
    global $assertions;
    ++$assertions;
    if (!$value) throw new RuntimeException('Assertion failed: ' . $description);
}
function rejects(callable $operation, string $description): void
{
    try { $operation(); }
    catch (UpgradeFailure $error) { check(true, $description); return; }
    throw new RuntimeException('Expected rejection: ' . $description);
}

final class FixtureStatement extends PDOStatement
{
    private array $rows;
    public function __construct(array $rows) { $this->rows = $rows; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetchColumn(int $column = 0): mixed { $row = array_shift($this->rows); return $row === null ? false : array_values($row)[$column]; }
    public function closeCursor(): bool { return true; }
}

final class FixturePdo extends PDO
{
    public array $executed = [];
    public string $engine = 'InnoDB';
    public bool $hasViews = false;
    public bool $failRows = false;
    private bool $transaction = false;
    public function __construct() {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->executed[] = $query;
        if (str_contains($query, 'COUNT(*)')) return new FixtureStatement([[$this->hasViews && str_contains($query, '.VIEWS') ? 1 : 0]]);
        if (str_contains($query, 'information_schema.TABLES')) return new FixtureStatement([['TABLE_NAME' => 'fixture', 'ENGINE' => $this->engine, 'TABLE_TYPE' => 'BASE TABLE']]);
        if ($query === 'SELECT @@SESSION.sql_mode') return new FixtureStatement([['STRICT_TRANS_TABLES']]);
        if ($query === 'SELECT @@SESSION.character_set_connection') return new FixtureStatement([['utf8mb4']]);
        if (str_starts_with($query, 'SHOW CREATE TABLE')) return new FixtureStatement([['fixture', 'CREATE TABLE `fixture` (`id` int, `payload` blob, `derived` int GENERATED ALWAYS AS (`id` + 1)) ENGINE=InnoDB']]);
        if (str_starts_with($query, 'SHOW FULL COLUMNS')) return new FixtureStatement([
            ['Field' => 'id', 'Type' => 'int', 'Extra' => ''],
            ['Field' => 'payload', 'Type' => 'blob', 'Extra' => ''],
            ['Field' => 'derived', 'Type' => 'int', 'Extra' => 'VIRTUAL GENERATED'],
        ]);
        if (str_starts_with($query, 'SELECT `id`,`payload`')) {
            if ($this->failRows) throw new RuntimeException('Simulated interrupted export');
            return new FixtureStatement([['1', "\0'\xff"], ['2', null]]);
        }
        throw new RuntimeException('Unexpected fixture SQL');
    }
    public function exec(string $statement): int|false { $this->executed[] = $statement; if (str_starts_with($statement, 'START TRANSACTION')) $this->transaction = true; return 0; }
    public function setAttribute(int $attribute, mixed $value): bool { return true; }
    public function quote(string $string, int $type = PDO::PARAM_STR): string|false { return "'" . str_replace("'", "''", $string) . "'"; }
    public function inTransaction(): bool { return $this->transaction; }
    public function commit(): bool { $this->transaction = false; return true; }
    public function rollBack(): bool { $this->transaction = false; return true; }
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jiuxiang-helper-test-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
try {
    check(runRouteVerificationFixture(), 'route verification constructs provider with the app without booting providers or auto-resolving an untyped argument');
    check(versionSatisfies('8.83.27', '^8.0'), 'Laravel 8 accepted');
    check(!versionSatisfies('9.0.0', '^8.0'), 'Laravel 9 rejected');
    check(versionSatisfies('7.0.2', '^6.3@stable || ^7.0'), 'Composer alternative accepted');
    check(!versionSatisfies('6.2.0', '^6.3@stable || ^7.0'), 'outdated dependency rejected');
    check(versionSatisfies('0.9.2', '^0.9.1') && !versionSatisfies('0.10.0', '^0.9.1'), 'caret zero-major boundaries');
    check(!versionSatisfies('dev-master', '^8.0'), 'unverifiable dev package rejected');
    check(versionSatisfies('8.x-dev', '^8.0'), 'Laravel numeric development branch accepted');
    check(versionSatisfies('8.83.x-dev', '^8.0'), 'minor numeric development branch accepted');
    check(versionSatisfies('8.9999999.9999999.9999999-dev', '^8.0'), 'Composer normalized numeric development version accepted');
    check(versionSatisfies('8.0.0-dev', '^8.0'), 'numeric prerelease uses Composer lower bound');
    check(!versionSatisfies('9.x-dev', '^8.0') && !versionSatisfies('9.0.0-dev', '^8.0'), 'next major development branches are rejected');
    check(!versionSatisfies('7.x-dev', '^8.0') && !versionSatisfies('8.82.x-dev', '^8.83'), 'development branches below the required range are rejected');
    check(!versionSatisfies('8.x-dev', '=8.83.27'), 'numeric development branch cannot satisfy an exact release');
    check(!versionSatisfies('8.x.3-dev', '^8.0') && !versionSatisfies('8.x.x.x.x-dev', '^8.0'), 'malformed numeric branches are rejected');
    check(installedPackageSatisfies(['version' => '8.x-dev', 'version_normalized' => '8.9999999.9999999.9999999-dev', 'extra' => ['branch-alias' => ['dev-master' => '8.x-dev']]], '^8.0'), 'reported server installed metadata is accepted');
    check(installedPackageSatisfies(['version' => 'dev-master', 'extra' => ['branch-alias' => ['dev-master' => '8.x-dev']]], '^8.0'), 'explicit installed branch alias is accepted');
    check(!installedPackageSatisfies(['version' => 'dev-master'], '^8.0'), 'named branch without numeric alias is rejected');
    check(!installedPackageSatisfies(['version' => 'dev-feature', 'extra' => ['branch-alias' => ['dev-master' => '8.x-dev']]], '^8.0'), 'another branch alias does not authorize the installed branch');
    check(!installedPackageSatisfies(['version' => 'dev-master', 'extra' => ['branch-alias' => ['dev-master' => '9.x-dev']]], '^8.0'), 'incompatible numeric branch alias is rejected');
    check(!installedPackageSatisfies(['version' => 'dev-master', 'extra' => ['branch-alias' => ['dev-master' => '8.83.27']]], '^8.0'), 'invalid stable branch alias is rejected');
    check(installedPackageSatisfies(['version_normalized' => '8.9999999.9999999.9999999-dev'], '^8.0'), 'normalized-only installed metadata is supported');
    rejects(fn() => versionSatisfies('1.0.0', 'unsupported'), 'unknown constraint fails closed');

    $client = ['encryption' => ['key' => str_repeat('K', 16), 'iv' => str_repeat('V', 16)]];
    $board = ['app_name' => 'Fixture', 'feature_enabled' => false, 'nested' => ['keep' => 42]];
    $config = ['v2board' => $board, 'appclient' => $client];
    assertSameAppSettings($config, $config);
    assertSameAppSettings(['v2board' => $board], $config);
    foreach (['key', 'iv'] as $name) {
        $changed = $config;
        $changed['appclient']['encryption'][$name] = str_repeat('N', 16);
        rejects(fn() => assertSameAppSettings($config, $changed), 'cached encryption mismatch');
    }
    $changed = $config;
    $changed['v2board']['app_client_path'] = 'another';
    rejects(fn() => assertSameAppSettings($config, $changed), 'cached API path mismatch');
    assertStandardCachePath('/site', '/site/bootstrap/cache/config.php');
    rejects(fn() => assertStandardCachePath('/site', '/site/bootstrap/cache/other.php'), 'full custom cache requires manual review');
    foreach (['jiuxiang', 'other', 'a9_private-one', str_repeat('a', 31)] as $path) {
        check(appPrefix(['app_client_path' => $path]) === $path, 'configured prefix preserved');
    }
    foreach ([null, '', 'admin', 'user', 'unsafe/slash', '1invalid', str_repeat('a', 32)] as $invalid) {
        check(appPrefix(['app_client_path' => $invalid]) === 'app', 'same fallback as AppClientSettings');
    }
    check(appPrefix(['secure_path' => 'foo', 'app_client_path' => 'foo']) === 'app', 'administrator prefix reserved');
    rejects(fn() => appPrefix(['secure_path' => 'app']), 'fallback cannot share admin route');
    rejects(fn() => effectiveEncryption([], []), 'full deployments require valid encryption');
    rejects(fn() => effectiveEncryption(['app_client_aes_key' => 'invalid'], $client), 'invalid explicit key does not silently fall back');
    $fromEnvironment = encryptionWithEnvironment([], ['APPCLIENT_AES_KEY' => str_repeat('E', 16), 'APPCLIENT_AES_IV' => str_repeat('I', 16)]);
    check(effectiveEncryption([], $fromEnvironment) === [str_repeat('E', 16), str_repeat('I', 16)], 'fresh V2Board without appclient.php accepts provisioned environment');
    check(effectiveEncryption(['app_client_aes_key' => str_repeat('K', 16), 'app_client_aes_iv' => str_repeat('V', 16)], $fromEnvironment) === array_values($client['encryption']), 'backend settings retain priority over environment');

    check(schemaDifference(['v2_user' => ['id']], ['v2_user' => ['id', 'email']]) === [], 'base schema permits additional columns');
    check(schemaDifference(['v2_server_vmess' => ['id']], []) === ['v2_server_vmess (table)'], 'missing base node table rejected');
    check(schemaDifference(['v2_user' => ['id', 'uuid']], ['v2_user' => ['id']]) === ['v2_user.uuid'], 'missing required column reported');

    rejects(fn() => run(['', 'configure']), 'no configure command');
    rejects(fn() => run(['', 'preflight', '--scope=bad']), 'invalid scope');
    check(migrationNames('fix', $directory) === [JiuxiangUpgrade\PROBE_MIGRATION], 'fix inputs independent of full package');
    file_put_contents($directory . '/migrations.txt', "database/migrations/old.php\ndatabase/migrations/" . JiuxiangUpgrade\PROBE_MIGRATION . ".php\n");
    check(migrationNames('full', $directory) === ['old', JiuxiangUpgrade\PROBE_MIGRATION], 'full migration names');
    check(count(schemaDifference(fixSchema(true), fixSchema(false))) === 2, 'both new fields required after install');
    rejects(fn() => newOutputPath(realpath($directory), $directory . '/test.sql'), 'no backup inside site');

    $cfg = ['default' => 'x', 'connections' => ['x' => ['driver' => 'mysql', 'database' => 'demo', 'host' => 'localhost']]];
    assertSameDatabase($cfg, $cfg);
    foreach (['host', 'port', 'username', 'unix_socket', 'database', 'prefix'] as $setting) {
        $other = $cfg;
        $other['connections']['x'][$setting] = 'different';
        rejects(fn() => assertSameDatabase($cfg, $other), 'cached DB identity mismatch');
    }

    $s = ['version' => 1, 'database' => 'a', 'scope' => 'full', 'settings' => ['k' => 'hash1']];
    writeSnapshot($directory . '/settings.json', $s);
    $withNew = array_replace_recursive($s, ['settings' => ['k2' => 'hash2']]);
    checkSettingsSnapshot(readJson($directory . '/settings.json'), $withNew);
    rejects(fn() => checkSettingsSnapshot($s, array_replace($s, ['database' => 'b'])), 'different DB');
    rejects(fn() => checkSettingsSnapshot($s, array_replace($s, ['settings' => []])), 'deleted setting');
    rejects(fn() => checkSettingsSnapshot($s, array_replace($s, ['settings' => ['k' => 'oops']])), 'altered setting');
    $s['scope'] = $withNew['scope'] = 'fix';
    rejects(fn() => checkSettingsSnapshot($s, $withNew), 'fix cannot seed defaults');

    $pdo = new FixturePdo();
    $pdo->hasViews = true;
    rejects(fn() => backupInventory($pdo), 'view backup unsupported explicitly');
    $pdo->hasViews = false; $pdo->engine = 'MyISAM';
    rejects(fn() => backupInventory($pdo), 'nontransactional backups rejected');
    $pdo->engine = 'InnoDB';
    if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
        $output = $directory . '/database.sql';
        backupDatabase($pdo, $output);
        $sql = file_get_contents($output);
        check(str_contains($sql, '-- JIUXIANG_BACKUP_COMPLETE'), 'backup completion marker appears only on success');
        check(str_contains($sql, "X'0027ff'"), 'binary values are exported without lossy text conversion');
        check(str_contains($sql, "('2',NULL)"), 'NULL values retained');
        check(str_contains($sql, 'INSERT INTO `fixture` (`id`,`payload`)'), 'generated columns excluded from INSERT');
        check(str_contains($sql, "SET TIME_ZONE='+00:00'") && in_array("SET SESSION time_zone='+00:00'", $pdo->executed, true), 'timestamp export and restore both use UTC');
        $charsetPosition = array_search('SET NAMES utf8mb4', $pdo->executed, true);
        $rowsPosition = array_search('SELECT `id`,`payload` FROM `fixture`', $pdo->executed, true);
        check(str_contains($sql, 'SET NAMES utf8mb4;') && $charsetPosition !== false && $rowsPosition !== false && $charsetPosition < $rowsPosition, 'utf8mb4 is selected before reading rows and in the restore SQL');
        check(!str_contains($sql, 'INSERT INTO `fixture` (`id`,`payload`,`derived`)'), 'generated column is never explicitly written');
        check(!$pdo->inTransaction(), 'export snapshot completes');
        rejects(fn() => backupDatabase($pdo, $output), 'existing backup is never overwritten');
        $pdo->failRows = true;
        try { backupDatabase($pdo, $directory . '/failed.sql'); check(false, 'interrupted backup must fail'); }
        catch (RuntimeException $error) { check(!file_exists($directory . '/failed.sql'), 'interrupted backup is not published'); }
        check(glob($directory . '/.database-part-*') === [], 'partial backups cleaned');
        check(!$pdo->inTransaction(), 'interrupted snapshot rolled back');
    } else {
        echo "SKIP: PDO MySQL-specific exporter fixtures (extension unavailable).\n";
    }
    echo "PASS: $assertions standalone deployment-helper checks. No live configuration or services accessed.\n";
} finally {
    // This directory was randomly created by this test and contains only its fixtures.
    foreach (glob($directory . '/*') ?: [] as $file) if (is_file($file)) unlink($file);
    foreach (glob($directory . '/.*') ?: [] as $file) if (is_file($file)) unlink($file);
    rmdir($directory);
}
