<?php
/**
 * Upgrade helper. preflight/verify never boot application service providers.
 * Only backup-database writes files, outside the site. No command modifies the DB.
 */
declare(strict_types=1);

namespace JiuxiangUpgrade;

use PDO;
use RuntimeException;
use Throwable;

final class UpgradeFailure extends RuntimeException {}

function fail(string $message): void { throw new UpgradeFailure($message); }

function readJson(string $path): array
{
    if (!is_file($path) || filesize($path) > 4194304) fail('Missing or invalid package metadata: ' . basename($path));
    $data = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) fail('Invalid JSON object: ' . basename($path));
    return $data;
}

/** Prefer Composer's parser; the fallback supports only the package's constraint forms. */
function versionSatisfies(string $version, string $constraint): bool
{
    // A named branch has no numeric compatibility guarantee. Its explicit
    // branch-alias is handled separately from installed package metadata.
    $version = preg_replace('/^v/', '', $version);
    if (preg_match('/^\d+\.\d+\.\d+(?:\.\d+)?(?:-dev)?$/', $version)) {
        $development = str_ends_with($version, '-dev');
        $parts = explode('.', $development ? substr($version, 0, -4) : $version);
        $normalized = implode('.', array_pad($parts, 4, '0')) . ($development ? '-dev' : '');
    } elseif (preg_match('/^\d+(?:\.\d+){0,2}(?:\.x){1,3}-dev$/i', $version)) {
        $parts = explode('.', substr(strtolower($version), 0, -4));
        if (count($parts) > 4) return false;
        $parts = array_map(static fn($part) => $part === 'x' ? '9999999' : $part, $parts);
        $normalized = implode('.', array_pad($parts, 4, '9999999')) . '-dev';
    } else {
        return false;
    }
    if (class_exists(\Composer\Semver\Semver::class)) {
        try {
            return \Composer\Semver\Semver::satisfies($version, $constraint);
        } catch (Throwable $error) {
            fail('Unsupported Composer version constraint in package metadata.');
        }
    }
    $version = $normalized;
    foreach (preg_split('/\s*\|\|\s*/', $constraint) as $alternative) {
        $alternative = preg_replace('/@[a-z]+/i', '', $alternative);
        $terms = preg_split('/[\s,]+/', trim($alternative), -1, PREG_SPLIT_NO_EMPTY);
        if (!$terms) return false;
        $matches = true;
        foreach ($terms as $term) {
            if ($term === '*') continue;
            if (!preg_match('/^(\^|~|>=|<=|>|<|==|=)?v?(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $term, $parts)) {
                fail('Unsupported Composer version constraint in package metadata.');
            }
            $operator = $parts[1] ?: '=';
            $major = (int)$parts[2]; $minor = (int)($parts[3] ?? 0); $patch = (int)($parts[4] ?? 0);
            $minimum = "$major.$minor.$patch.0";
            if ($operator === '^' || $operator === '~') {
                if ($operator === '~') $maximum = isset($parts[4]) ? "$major." . ($minor + 1) . '.0.0-dev' : ($major + 1) . '.0.0.0-dev';
                elseif ($major > 0) $maximum = ($major + 1) . '.0.0.0-dev';
                elseif ($minor > 0) $maximum = '0.' . ($minor + 1) . '.0.0-dev';
                else $maximum = '0.0.' . ($patch + 1) . '.0-dev';
                $matches = $matches && version_compare($version, $minimum . '-dev', '>=') && version_compare($version, $maximum, '<');
            } else {
                if ($operator === '>=' || $operator === '<') $minimum .= '-dev';
                $matches = $matches && version_compare($version, $minimum, $operator);
            }
        }
        if ($matches) return true;
    }
    return false;
}

function installedPackageSatisfies(array $package, string $constraint): bool
{
    $version = $package['version'] ?? $package['version_normalized'] ?? null;
    if (!is_string($version)) return false;
    if (versionSatisfies($version, $constraint)) return true;
    if (!str_starts_with($version, 'dev-')) return false;
    $alias = $package['extra']['branch-alias'][$version] ?? null;
    // Only the alias for the installed named branch may establish a numeric
    // range. A different branch's alias or unversioned dev-master is not enough.
    return is_string($alias) && str_ends_with($alias, '-dev') && versionSatisfies($alias, $constraint);
}

function effectiveEncryption(array $board, array $client): array
{
    $encryption = $client['encryption'] ?? [];
    $cipher = (string)($encryption['cipher'] ?? 'aes-128-cbc');
    $key = (string)(($board['app_client_aes_key'] ?? '') ?: ($encryption['key'] ?? ''));
    $iv = (string)(($board['app_client_aes_iv'] ?? '') ?: ($encryption['iv'] ?? ''));
    if (strtolower($cipher) !== 'aes-128-cbc' || strlen($key) !== 16 || strlen($iv) !== 16) {
        fail('Valid AES-128-CBC key and IV (16 bytes each) are required in target APP settings or APPCLIENT_AES_KEY/IV. Values are never printed.');
    }
    return [$key, $iv];
}

/** Fresh V2Board installations have no appclient.php, but can provision AES in .env. */
function encryptionWithEnvironment(array $client, array $environment): array
{
    foreach (['key' => 'APPCLIENT_AES_KEY', 'iv' => 'APPCLIENT_AES_IV', 'cipher' => 'APPCLIENT_AES_CIPHER'] as $field => $variable) {
        if (isset($environment[$variable]) && $environment[$variable] !== '') {
            $client['encryption'][$field] = $environment[$variable];
        }
    }
    return $client;
}

/** Same fallback and reserved segments as AppClientSettings::path(). */
function appPrefix(array $board): string
{
    $path = (string)($board['app_client_path'] ?? 'app');
    $admin = array_key_exists('secure_path', $board) ? $board['secure_path'] : ($board['frontend_admin_path'] ?? null);
    $reserved = ['admin', 'client', 'guest', 'server', 'user', 'staff', 'passport', 'shop'];
    if (!preg_match('/^[a-z][a-z0-9_-]{0,30}\z/', $path) || $path === $admin || in_array($path, $reserved, true)) {
        $path = 'app';
    }
    if ($path === $admin) fail('Administrator and effective App route prefixes conflict.');
    return $path;
}

function assertSameAppSettings(array $cached, array $fresh): void
{
    $board = $cached['v2board'] ?? [];
    $target = $fresh['v2board'] ?? [];
    if (appPrefix($board) !== appPrefix($target)) {
        fail('Cached and fresh App prefixes differ. Reconcile them before a full deployment.');
    }
    // An unextended site may not have App encryption settings at all. If
    // supplied, compare the effective values without storing or printing them.
    if (isset($cached['appclient']) || !empty($board['app_client_aes_key']) || !empty($board['app_client_aes_iv'])) {
        $old = effectiveEncryption($board, $cached['appclient'] ?? []);
        $new = effectiveEncryption($target, $fresh['appclient'] ?? []);
        if (!hash_equals($old[0], $new[0]) || !hash_equals($old[1], $new[1])) {
            fail('Cached and fresh App encryption settings differ. Reconcile them before a full deployment.');
        }
    }
}

function assertStandardCachePath(string $site, string $path): void
{
    // The installer can rebuild only the standard configuration cache.
    $relative = 'bootstrap/cache/config.php';
    $path = str_replace('\\', '/', $path);
    if ($path !== $relative && $path !== str_replace('\\', '/', $site) . '/' . $relative) {
        fail('Full deployment cannot safely rebuild a custom APP_CONFIG_CACHE.');
    }
}

function assertAutoload(object $loader, string $site, string $scope): void
{
    if ($scope === 'fix') {
        // This scope replaces existing classes only. No Library mapping or new vendor is required.
        foreach (['Services\\SmartRoute\\BehaviorTrustScorer', 'Services\\SmartRoute\\TelemetryIngestService',
            'Http\\Controllers\\V1\\Admin\\SmartRouteController'] as $class) {
            $path = $loader->findFile('App\\' . $class);
            if (!$path || !is_file($path) || realpath($path) !== realpath($site . '/app/' . str_replace('\\', '/', $class) . '.php')) {
                fail('Cannot locate installed SmartRoute class: ' . $class);
            }
        }
        return;
    }
    if (!method_exists($loader, 'isClassMapAuthoritative') || $loader->isClassMapAuthoritative()) {
        fail('Composer authoritative classmaps are unsupported for full deployment.');
    }
    $prefixes = $loader->getPrefixesPsr4();
    foreach (['App\\' => 'app', 'Library\\' => 'library'] as $prefix => $directory) {
        $expected = realpath($site . '/' . $directory);
        $actual = array_map('realpath', $prefixes[$prefix] ?? []);
        if ($expected === false || !in_array($expected, $actual, true)) {
            fail('Target Composer PSR-4 mapping is incompatible: ' . $prefix);
        }
    }
}

/** Load fresh config without the console kernel, provider boot, cache writes or log writes. */
function loadTarget(string $site, string $scope): array
{
    $site = realpath($site) ?: '';
    foreach (['artisan', 'vendor/autoload.php', 'bootstrap/app.php', 'config/app.php', 'config/v2board.php', 'routes/console.php'] as $file) {
        if ($site === '' || !is_file($site . '/' . $file)) fail('Target is not a supported installed V2Board site; missing ' . $file);
    }
    if (is_link($site . '/config') || is_link($site . '/config/v2board.php')) fail('The configuration directory and v2board.php must not be symbolic links.');
    $loader = require $site . '/vendor/autoload.php';
    assertAutoload($loader, $site, $scope);
    $app = require $site . '/bootstrap/app.php';
    if (!$app instanceof \Illuminate\Foundation\Application || realpath($app->basePath()) !== $site) fail('Unexpected target Laravel bootstrap.');
    if (!str_starts_with($app->version(), '8.') || !method_exists(\Illuminate\Database\Query\Builder::class, 'upsert')) {
        fail('Laravel 8 with database upsert support is required.');
    }
    $env = new class extends \Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables {
        protected function writeErrorAndDie(\Dotenv\Exception\InvalidFileException $error)
        {
            // Laravel's default handler may echo the offending secret to stderr.
            fail('The target environment file could not be parsed.');
        }
    };
    // A custom cache path may itself come from .env if there is no standard cache.
    $initiallyCached = $app->configurationIsCached();
    if (!$initiallyCached) $env->bootstrap($app);
    $cachePath = $app->getCachedConfigPath();
    // Laravel skips .env and reads cached config when this path exists. Override only
    // this process, so old cached secrets cannot hide newer target settings.
    $cacheKey = 'APP_CONFIG_CACHE';
    $previous = [getenv($cacheKey), $_ENV[$cacheKey] ?? null, $_SERVER[$cacheKey] ?? null];
    $unused = $site . '/bootstrap/cache/.upgrade-readonly-' . bin2hex(random_bytes(12));
    putenv($cacheKey . '=' . $unused); $_ENV[$cacheKey] = $unused; $_SERVER[$cacheKey] = $unused;
    ob_start();
    try {
        if ($initiallyCached) $env->bootstrap($app);
        if ($app->configurationIsCached()) fail('Unable to inspect uncached database settings.');
        (new \Illuminate\Foundation\Bootstrap\LoadConfiguration())->bootstrap($app);
        if ($scope === 'full') {
            assertStandardCachePath($site, $cachePath);
            // A currently active cache may mask an alternate path declared in .env.
            $file = $app->environmentFilePath();
            if (is_file($file)) {
                $contents = file_get_contents($file);
                if (str_contains($contents, $cacheKey)) {
                    $variables = \Dotenv\Dotenv::parse($contents);
                    if (isset($variables[$cacheKey])) assertStandardCachePath($site, $variables[$cacheKey]);
                }
            }
        }
        if (is_file($cachePath)) {
            $cached = require $cachePath;
            assertSameDatabase($cached['database'] ?? [], $app['config']->get('database', []));
            if ($scope === 'full') assertSameAppSettings($cached, $app['config']->all());
        }
    } finally {
        ob_end_clean();
        $previous[0] === false ? putenv($cacheKey) : putenv($cacheKey . '=' . $previous[0]);
        $previous[1] === null ? unsetEnvEntry($_ENV, $cacheKey) : $_ENV[$cacheKey] = $previous[1];
        $previous[2] === null ? unsetEnvEntry($_SERVER, $cacheKey) : $_SERVER[$cacheKey] = $previous[2];
    }
    return [$app, $site];
}

function unsetEnvEntry(array &$values, string $key): void { unset($values[$key]); }

function checkDependencies(string $site, array $required): void
{
    if (!versionSatisfies(PHP_VERSION, $required['php'] ?? '^8.0')) fail('The target CLI PHP version does not satisfy the package requirement.');
    foreach (['openssl', 'pdo_mysql', 'mbstring', 'json', 'ctype', 'tokenizer', 'fileinfo', 'xml', 'curl', 'pcntl', 'posix'] as $extension) {
        if (!extension_loaded($extension)) fail('Missing CLI PHP extension: ' . $extension);
    }
    $installed = readJson($site . '/vendor/composer/installed.json');
    $versions = [];
    foreach (($installed['packages'] ?? $installed) as $package) {
        if (isset($package['name'])) $versions[$package['name']] = $package;
    }
    foreach (($required['packages'] ?? $required['require'] ?? $required) as $name => $constraint) {
        if ($name === 'php') continue;
        if (str_starts_with($name, 'ext-')) {
            if (!extension_loaded(substr($name, 4))) fail('Missing required PHP extension: ' . $name);
            continue;
        }
        if (!is_string($constraint) || !isset($versions[$name]) || !installedPackageSatisfies($versions[$name], $constraint)) {
            fail('Missing or incompatible target Composer package: ' . $name . '. Install compatible dependencies before deployment.');
        }
    }
}

function databaseConnection(array $config): array
{
    $connection = $config['connections'][$config['default'] ?? ''] ?? null;
    if (!is_array($connection)) fail('The target database configuration is missing.');
    if (!empty($connection['url'])) {
        $connection = (new \Illuminate\Database\ConfigurationUrlParser())->parseConfiguration($connection);
    }
    if (($connection['driver'] ?? '') !== 'mysql' || empty($connection['database'])
        || !empty($connection['prefix']) || isset($connection['read']) || isset($connection['write'])
        || is_array($connection['host'] ?? null)) {
        fail('Only a single MySQL/MariaDB database with no table prefix is supported.');
    }
    return $connection;
}

function databaseIdentity(array $config): string
{
    $connection = databaseConnection($config);
    $socket = (string)($connection['unix_socket'] ?? '');
    $server = $socket !== '' ? ['socket', $socket]
        : ['host', (string)($connection['host'] ?? ''), (string)($connection['port'] ?? '3306')];
    return hash('sha256', serialize([$server, (string)$connection['database'], (string)($connection['username'] ?? '')]));
}

function assertSameDatabase(array $cached, array $fresh): void
{
    if (!hash_equals(databaseIdentity($cached), databaseIdentity($fresh))) {
        fail('Cached and fresh database settings select different targets. Reconcile them before deployment.');
    }
}

function database(object $app): PDO
{
    $config = $app['config'];
    $name = $config->get('database.default');
    $connection = databaseConnection($config->get('database', []));
    $connection['options'][PDO::ATTR_TIMEOUT] = 10;
    $db = (new \Illuminate\Database\Connectors\ConnectionFactory($app))->make($connection, (string)$name);
    $pdo = $db->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== (string)$connection['database']) {
        fail('The active database does not match the selected target.');
    }
    return $pdo;
}

function checkRedisAndQueues(object $app): void
{
    $config = $app['config'];
    if ($config->get('cache.default') !== 'redis') fail('CACHE_DRIVER must be redis for App/SmartRoute deployment.');
    $queueDefault = (string)$config->get('queue.default');
    if ($config->get('queue.connections.' . $queueDefault . '.driver') !== 'redis') fail('The default queue driver must be redis.');
    $redis = $config->get('database.redis', []);
    $client = $redis['client'] ?? 'phpredis';
    if (($client === 'phpredis' && !extension_loaded('redis')) || ($client === 'predis' && !class_exists('Predis\\Client'))) fail('The configured Redis client is not installed.');
    $manager = new \Illuminate\Redis\RedisManager($app, $client, $redis);
    $connections = array_unique(['default', $config->get('cache.stores.redis.connection', 'default'), $config->get('horizon.use', 'default'), $config->get('queue.connections.' . $queueDefault . '.connection', 'default')]);
    foreach ($connections as $name) {
        $answer = $manager->connection($name)->command('ping', []);
        if ($answer !== true && strtoupper(ltrim((string)$answer, '+')) !== 'PONG') fail('Redis PING did not succeed.');
    }
    $environment = (string)$config->get('app.env', 'production');
    $supervisors = $config->get('horizon.environments.' . $environment, $config->get('horizon.environments.*', []));
    $queues = [];
    foreach ($supervisors as $name => $settings) {
        $settings = array_merge($config->get('horizon.defaults.' . $name, []), $settings);
        if (($settings['connection'] ?? '') !== $queueDefault) continue;
        $queueList = $settings['queue'] ?? [];
        $queues = array_merge($queues, is_array($queueList) ? $queueList : explode(',', $queueList));
    }
    foreach (['smart_route_telemetry', 'send_email_mass'] as $queue) {
        if (!in_array($queue, $queues, true)) fail('Configure a Horizon supervisor for the active environment to consume queue: ' . $queue);
    }
}

function schemaDifference(array $expected, array $actual): array
{
    $missing = [];
    foreach ($expected as $table => $columns) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', (string)$table) || !is_array($columns)) fail('Invalid schema contract.');
        if (!array_key_exists($table, $actual)) { $missing[] = $table . ' (table)'; continue; }
        foreach ($columns as $column) {
            if (!is_string($column) || !preg_match('/^[a-zA-Z0-9_]+$/', $column)) fail('Invalid schema column contract.');
            if (!in_array($column, $actual[$table], true)) $missing[] = $table . '.' . $column;
        }
    }
    return $missing;
}

function checkSchema(PDO $pdo, array $expected): void
{
    if (!$expected) fail('Schema contract must not be empty.');
    $actual = [];
    $query = $pdo->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()');
    foreach ($query as $column) $actual[$column['TABLE_NAME']][] = $column['COLUMN_NAME'];
    $query->closeCursor();
    $missing = schemaDifference($expected, $actual);
    if ($missing) fail('Target schema is incompatible; missing: ' . implode(', ', array_slice($missing, 0, 30)) . (count($missing) > 30 ? ' ...' : ''));
}

function quoteIdentifier(string $name): string { return '`' . str_replace('`', '``', $name) . '`'; }

/** Fail explicitly on objects this streaming exporter cannot preserve. */
function backupInventory(PDO $pdo): array
{
    foreach ([
        'views' => "SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()",
        'triggers' => "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()",
        'routines' => "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()",
        'events' => "SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()",
    ] as $kind => $sql) {
        if ((int)$pdo->query($sql)->fetchColumn() > 0) fail('Automatic database backup does not support ' . $kind . '; use an operator-reviewed complete dump workflow instead.');
    }
    $tables = $pdo->query("SELECT TABLE_NAME, ENGINE, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC);
    if (!$tables) fail('Refusing to back up an empty database.');
    foreach ($tables as $table) {
        if ($table['TABLE_TYPE'] !== 'BASE TABLE' || strtoupper((string)$table['ENGINE']) !== 'INNODB') fail('Automatic consistent backup requires all target tables to use InnoDB.');
    }
    return array_column($tables, 'TABLE_NAME');
}

function streamWrite($file, string $data): void
{
    $length = strlen($data); $offset = 0;
    while ($offset < $length) {
        $written = fwrite($file, substr($data, $offset));
        if ($written === false || $written === 0) fail('Unable to write the backup; check free disk space.');
        $offset += $written;
    }
}

function backupDatabase(PDO $pdo, string $output, ?callable $snapshot = null): void
{
    $directory = realpath(dirname($output));
    if ($directory === false || file_exists($output) || is_link($output)) fail('The backup directory must exist and the output file must be new.');
    $tables = backupInventory($pdo);
    $temporary = tempnam($directory, '.database-part-');
    if ($temporary === false || !chmod($temporary, 0600)) fail('Cannot create a private database backup.');
    $file = fopen($temporary, 'wb');
    if ($file === false) { unlink($temporary); fail('Cannot open the database backup.'); }
    try {
        $sqlMode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        // Legacy sites can use utf8mb3/latin1 connections while individual tables
        // contain utf8mb4 text. Export through utf8mb4 to avoid lossy conversion.
        // This changes only this private PDO session, never the site's settings.
        $pdo->exec('SET NAMES utf8mb4');
        $charset = 'utf8mb4';
        // TIMESTAMP values must not depend on the export/restore machine time zone.
        $pdo->exec("SET SESSION time_zone='+00:00'");
        $timeZone = '+00:00';
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        if ($snapshot !== null) $snapshot($pdo);
        streamWrite($file, "-- Jiuxiang deployment backup; restore into the intended database.\nSET @JX_OLD_FK=@@FOREIGN_KEY_CHECKS;\nSET FOREIGN_KEY_CHECKS=0;\nSET @JX_OLD_MODE=@@SQL_MODE;\nSET @JX_OLD_TZ=@@TIME_ZONE;\nSET TIME_ZONE=" . $pdo->quote($timeZone) . ";\nSET SQL_MODE=" . $pdo->quote(trim($sqlMode . ',NO_AUTO_VALUE_ON_ZERO', ',')) . ";\nSET NAMES $charset;\n");
        $definitions = [];
        foreach ($tables as $table) {
            $name = quoteIdentifier($table);
            $definition = $pdo->query('SHOW CREATE TABLE ' . $name)->fetch(PDO::FETCH_NUM);
            $definitions[$table] = $definition[1];
            streamWrite($file, "\nDROP TABLE IF EXISTS $name;\n" . $definition[1] . ";\n");
            $columns = $pdo->query('SHOW FULL COLUMNS FROM ' . $name)->fetchAll(PDO::FETCH_ASSOC);
            $columns = array_values(array_filter($columns, static fn(array $column): bool => !preg_match('/(?:VIRTUAL|STORED) GENERATED/i', $column['Extra'])));
            $names = implode(',', array_map(static fn(array $column): string => quoteIdentifier($column['Field']), $columns));
            if ($names === '') fail('Cannot export a table with no writable columns.');
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $rows = $pdo->query('SELECT ' . $names . ' FROM ' . $name);
            while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                $values = [];
                foreach ($row as $index => $value) {
                    if ($value === null) $values[] = 'NULL';
                    elseif (preg_match('/^(?:tinyblob|blob|mediumblob|longblob|binary|varbinary|bit)\b/i', $columns[$index]['Type'])) $values[] = "X'" . bin2hex((string)$value) . "'";
                    else $values[] = $pdo->quote((string)$value);
                }
                streamWrite($file, 'INSERT INTO ' . $name . ' (' . $names . ') VALUES (' . implode(',', $values) . ");\n");
            }
            $rows->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
        if ($tables !== backupInventory($pdo)) fail('Database objects changed during backup; retry with schema changes stopped.');
        foreach ($definitions as $table => $definition) {
            $current = $pdo->query('SHOW CREATE TABLE ' . quoteIdentifier($table))->fetch(PDO::FETCH_NUM);
            // AUTO_INCREMENT can advance during a consistent snapshot; other DDL must not change.
            $normalize = static fn(string $sql): string => preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql);
            if ($normalize($current[1]) !== $normalize($definition)) fail('A table definition changed during backup; retry with schema changes stopped.');
        }
        $pdo->commit();
        streamWrite($file, "\nSET SQL_MODE=@JX_OLD_MODE;\nSET TIME_ZONE=@JX_OLD_TZ;\nSET FOREIGN_KEY_CHECKS=@JX_OLD_FK;\n-- JIUXIANG_BACKUP_COMPLETE\n");
        if (!fflush($file) || (function_exists('fsync') && !fsync($file))) fail('Cannot flush the database backup.');
        fclose($file); $file = null;
        if (file_exists($output) || is_link($output) || !rename($temporary, $output)) fail('Cannot finalize the database backup.');
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        if (is_resource($file)) fclose($file);
        if (is_file($temporary)) unlink($temporary);
    }
}

const PROBE_MIGRATION = '2026_12_05_000001_add_smartroute_probe_review';

function fixSchema(bool $installed): array
{
    $tables = [
        'v2_sr_device_profiles' => 'id user_id device_id status trust_level behavior_score exposure_tier exposure_tier_override cooldown_until created_at updated_at',
        'v2_sr_audit_logs' => 'id operator_type operator_id target_type target_id action reason before_json after_json created_at',
        'v2_sr_behavior_daily_agg' => 'user_id device_id date active_flag stable_session_count stable_connected_minutes effective_bytes_up effective_bytes_down bidirectional_active_windows probe_only_session_count distinct_destinations_daily burstiness_ratio probe_without_connect_ratio',
        'v2_sr_telemetry_events' => 'user_id device_id session_id event_type occurred_at created_at',
        'v2_sr_client_sessions' => 'user_id device_id session_id session_type started_at ended_at manual_single_test_count manual_batch_test_count effective_connected_seconds connection_presence_seconds effective_bytes_up effective_bytes_down bidirectional_active_windows distinct_destinations_count created_at',
        'v2_sr_trust_profiles' => 'id user_id device_id trust_level behavior_score exposure_tier last_upgrade_reason last_downgrade_reason last_evaluated_at',
        'v2_sr_settings' => 'section key_name value_json',
    ];
    if ($installed) $tables['v2_sr_device_profiles'] .= ' probe_reviewed_at manual_ban_until';
    return array_map(static fn($columns) => explode(' ', $columns), $tables);
}

function migrationNames(string $scope, string $package): array
{
    if ($scope === 'fix') return [PROBE_MIGRATION];
    $names = [];
    foreach (file($package . '/migrations.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $path) {
        if (!preg_match('#^database/migrations/([a-z0-9_]+)\.php\z#', $path, $match)) fail('Invalid migration manifest.');
        $names[] = $match[1];
    }
    if (!in_array(PROBE_MIGRATION, $names, true)) fail('Missing device review migration in full package.');
    return $names;
}

function hasTable(PDO $pdo, string $table): bool
{
    $query = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $query->execute([$table]);
    return (bool)$query->fetchColumn();
}

function missingMigrations(PDO $pdo, string $table, array $names): array
{
    if (!preg_match('/^[a-zA-Z0-9_]+\z/', $table)) fail('Invalid migrations table name.');
    if (!hasTable($pdo, $table)) return $names;
    $recorded = $pdo->query('SELECT migration FROM ' . quoteIdentifier($table))->fetchAll(PDO::FETCH_COLUMN);
    return array_diff($names, $recorded);
}

function checkReviewColumns(PDO $pdo, bool $required): void
{
    $query = $pdo->query("SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'v2_sr_device_profiles'
        AND COLUMN_NAME IN ('probe_reviewed_at','manual_ban_until')");
    $columns = $query->fetchAll(PDO::FETCH_ASSOC);
    if ($required && count($columns) !== 2) fail('Device review migration is recorded but its columns are missing.');
    foreach ($columns as $column) {
        if (!preg_match('/^(?:big)?int(?:\(\d+\))? unsigned\z/i', $column['COLUMN_TYPE'])
            || $column['IS_NULLABLE'] !== 'YES') {
            fail('Existing device review columns have an incompatible type.');
        }
    }
}

/** Compare exact persisted values. Full upgrade may seed absent defaults but must preserve every old value. */
function settingsSnapshot(PDO $pdo, string $identity, string $scope): array
{
    $settings = [];
    if (hasTable($pdo, 'v2_sr_settings')) {
        $rows = $pdo->query('SELECT HEX(section) AS section, HEX(key_name) AS key_name, HEX(value_json) AS value_json FROM v2_sr_settings');
        foreach ($rows as $row) {
            $key = hash('sha256', serialize([$row['section'], $row['key_name']]));
            if (isset($settings[$key])) fail('Duplicate SmartRoute setting keys.');
            $settings[$key] = hash('sha256', serialize($row['value_json']));
        }
    }
    return ['version' => 1, 'database' => $identity, 'scope' => $scope, 'settings' => $settings];
}

function checkSettingsSnapshot(array $before, array $after): void
{
    if (($before['version'] ?? null) !== 1 || ($before['scope'] ?? null) !== $after['scope']
        || ($before['database'] ?? null) !== $after['database'] || !is_array($before['settings'] ?? null)) {
        fail('Invalid settings snapshot or a different database or deployment scope was selected.');
    }
    if ($after['scope'] === 'fix' && count($before['settings']) !== count($after['settings'])) {
        fail('SmartRoute settings changed during deployment.');
    }
    foreach ($before['settings'] as $key => $value) {
        if (!is_string($value) || ($after['settings'][$key] ?? null) !== $value) {
            fail('An existing SmartRoute setting was changed or removed.');
        }
    }
}

function newOutputPath(string $site, string $file): string
{
    $parent = realpath(dirname($file));
    if (!$parent || !is_dir($parent) || $parent === $site || str_starts_with($parent, $site . DIRECTORY_SEPARATOR)
        || is_link($file) || file_exists($file)) fail('Use a new backup file in a private directory outside the target site.');
    return $parent . DIRECTORY_SEPARATOR . basename($file);
}

function writeSnapshot(string $path, array $snapshot): void
{
    $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
    if (strlen($json) > 4194304) fail('Settings snapshot exceeds the supported size.');
    $file = fopen($path, 'xb');
    if (!$file) fail('Unable to create settings snapshot.');
    try {
        if (!chmod($path, 0600)) fail('Unable to secure settings snapshot.');
        streamWrite($file, $json);
        if (!fflush($file) || (function_exists('fsync') && !fsync($file))) fail('Unable to flush settings snapshot.');
    } finally {
        fclose($file);
    }
    if (readJson($path) !== $snapshot) fail('Settings snapshot verification failed.');
}

function verifyRoutes(object $app, string $prefix): void
{
    // Register only route definitions. No application providers, controllers or requests run.
    \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $router = $app['router'];
    // ServiceProvider takes an untyped $app constructor argument. The minimal
    // bootstrap deliberately does not register application providers, so the
    // container cannot auto-resolve this constructor through make().
    $provider = new \App\Providers\RouteServiceProvider($app);
    if (!method_exists($provider, 'map')) fail('Unsupported target RouteServiceProvider.');
    // web.php uses the global Route alias, normally installed by RegisterFacades.
    if (!class_exists('Route', false)) class_alias(\Illuminate\Support\Facades\Route::class, 'Route');
    $provider->map();
    $expected = [
        "POST api/v1/$prefix/login",
        "GET api/v1/$prefix/subscribe",
        "POST api/v1/$prefix/device/self-service/verify",
        "POST api/v1/$prefix/smart-route/device/register",
        "POST api/v1/$prefix/smart-route/manifest/resolve",
        "POST api/v1/$prefix/smart-route/provider/fetch",
    ];
    $actual = [];
    foreach ($router->getRoutes() as $route) foreach ($route->methods() as $method) $actual[] = $method . ' ' . ltrim($route->uri(), '/');
    $missing = array_diff($expected, $actual);
    if ($missing) fail('Required App routes were not registered under the configured prefix.');
}

function run(array $arguments): int
{
    $command = $arguments[1] ?? '';
    if (!in_array($command, ['preflight', 'backup-database', 'verify', 'current'], true)) {
        fail('Usage: upgrade-helper.php preflight|backup-database|verify|current --site=PATH --package=PATH [--scope=fix|full] [--output=SQL] [--settings-snapshot=JSON]');
    }
    $options = [];
    foreach (array_slice($arguments, 2) as $argument) {
        if (!preg_match('/^--(site|package|scope|output|settings-snapshot)=(.+)$/s', $argument, $match) || isset($options[$match[1]])) fail('Invalid or duplicate helper option.');
        $options[$match[1]] = $match[2];
    }
    $scope = $options['scope'] ?? 'fix';
    if (!in_array($scope, ['fix', 'full'], true)) fail('Unknown deployment scope.');
    if (empty($options['site'])) fail('--site is required.');
    $package = $options['package'] ?? '';
    if ($package === '' || !is_dir($package)) fail('--package must point to the extracted upgrade package.');
    if (($command === 'backup-database') !== isset($options['output'])) fail('--output is required only for backup-database.');
    $snapshot = $options['settings-snapshot'] ?? null;
    if ($snapshot !== null && !in_array($command, ['backup-database', 'verify'], true)) fail('Unexpected settings snapshot option.');

    $GLOBALS['upgrade_stage'] = 'loading target configuration';
    [$app, $site] = loadTarget($options['site'], $scope);
    if ($scope === 'full') {
        $board = $app['config']->get('v2board');
        $client = $app['config']->get('appclient', []);
        if (!is_array($board) || !is_array($client)) fail('The target application configuration must return arrays.');
        // Only a missing client file will be installed. Never substitute environment
        // values for an existing file that does not consume those variables.
        if (!is_file($site . '/config/appclient.php')) {
            $client = encryptionWithEnvironment([], [
                'APPCLIENT_AES_KEY' => \env('APPCLIENT_AES_KEY'),
                'APPCLIENT_AES_IV' => \env('APPCLIENT_AES_IV'),
                'APPCLIENT_AES_CIPHER' => \env('APPCLIENT_AES_CIPHER'),
            ]);
        }
        effectiveEncryption($board, $client);
        $prefix = appPrefix($board);
        $GLOBALS['upgrade_stage'] = 'checking target dependencies';
        checkDependencies($site, readJson($package . '/composer-required.json'));
        $GLOBALS['upgrade_stage'] = 'checking Redis and Horizon queues';
        checkRedisAndQueues($app);
    }

    $GLOBALS['upgrade_stage'] = 'connecting to MySQL/MariaDB';
    $pdo = database($app);
    $identity = databaseIdentity($app['config']->get('database', []));
    $GLOBALS['upgrade_stage'] = 'checking migration records';
    $missing = missingMigrations($pdo, (string)$app['config']->get('database.migrations', 'migrations'), migrationNames($scope, $package));
    checkReviewColumns($pdo, !in_array(PROBE_MIGRATION, $missing, true));
    if ($command === 'verify' && $missing) fail('Required database migrations are not recorded: ' . implode(', ', $missing));

    $GLOBALS['upgrade_stage'] = 'checking database schema';
    $installed = !$missing;
    if ($scope === 'full') {
        $contract = readJson($package . '/schema-contract.json');
        checkSchema($pdo, $contract[$installed ? 'installed_tables' : 'required_tables'] ?? []);
    }
    if ($scope === 'fix' || $installed) checkSchema($pdo, fixSchema($installed));
    if ($command === 'current' && $missing) return 10;

    if ($command === 'backup-database') {
        $GLOBALS['upgrade_stage'] = 'exporting the database';
        $output = newOutputPath($site, $options['output']);
        if ($snapshot !== null) {
            $snapshot = newOutputPath($site, $snapshot);
            if ($output === $snapshot) fail('Use distinct backup and settings snapshot filenames.');
        }
        $before = null;
        backupDatabase($pdo, $output, $snapshot === null ? null : static function (PDO $db) use (&$before, $identity, $scope) {
            $before = settingsSnapshot($db, $identity, $scope);
        });
        if ($snapshot !== null) writeSnapshot($snapshot, $before);
        echo "OK: complete InnoDB database snapshot exported with private permissions.\n";
    } elseif ($command === 'preflight') {
        $GLOBALS['upgrade_stage'] = 'checking database backup support';
        backupInventory($pdo);
        echo "OK: read-only $scope preflight passed.\n";
    } else {
        if ($snapshot !== null) {
            $GLOBALS['upgrade_stage'] = 'checking stored SmartRoute settings';
            checkSettingsSnapshot(readJson($snapshot), settingsSnapshot($pdo, $identity, $scope));
            echo "OK: pre-existing SmartRoute settings are intact.\n";
        }
        if ($scope === 'full') {
            $GLOBALS['upgrade_stage'] = 'checking App route registration';
            verifyRoutes($app, $prefix);
            echo "OK: App routes, dependencies, encryption, Redis and queue configuration verified.\n";
        }
        echo "OK: installed $scope schema and migration records verified.\n";
    }
    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    ini_set('display_errors', '0'); ini_set('log_errors', '0');
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) return true;
        if (!(error_reporting() & $severity)) return false;
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });
    try { exit(run($argv)); }
    catch (UpgradeFailure $error) { fwrite(STDERR, 'ERROR: ' . $error->getMessage() . "\n"); exit(1); }
    catch (Throwable $error) {
        // PDO/Dotenv/bootstrap errors can contain credentials. Never emit their messages or traces.
        fwrite(STDERR, 'ERROR: failed while ' . ($GLOBALS['upgrade_stage'] ?? 'reading package metadata') . '; underlying error details were suppressed to protect credentials.' . "\n");
        exit(1);
    }
}
