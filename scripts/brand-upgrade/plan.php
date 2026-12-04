<?php
// Generate a file plan only. Never execute PHP from the payload or write to the site.
declare(strict_types=1);

/** Host backup and PHP must see the same writable file tree. */
function siteMount(string $inventory, string $site): string
{
    $mounts = json_decode(file_get_contents($inventory), true, 512, JSON_THROW_ON_ERROR);
    $best = null;
    foreach ($mounts as $mount) {
        $path = rtrim($mount['Destination'] ?? '', '/');
        if (str_starts_with($path, $site . '/')) {
            throw new RuntimeException("Nested Docker mount shadows the host backup: $path");
        }
        if ($path !== '' && ($site === $path || str_starts_with($site, $path . '/'))
            && ($best === null || strlen($path) > strlen($best['Destination']))) {
            $best = $mount;
            $best['Destination'] = $path;
        }
    }
    if (!$best || !in_array($best['Type'] ?? '', ['bind', 'volume'], true)
        || ($best['RW'] ?? false) !== true || empty($best['Source'])) {
        throw new RuntimeException('Site must be on a writable local Docker mount.');
    }
    return rtrim($best['Source'], '/') . substr($site, strlen($best['Destination']));
}

function preserveExisting(string $p): bool
{
    foreach (['config/', 'resources/rules/', 'resources/lang/', 'resources/views/mail/',
              'resources/views/errors/', 'storage/'] as $prefix) {
        if (str_starts_with($p, $prefix)) return true;
    }
    return $p === 'database/schema/app-smartroute-settings.json';
}

function digest(string $file): string
{
    $h = hash_file('sha256', $file);
    if (!$h) throw new RuntimeException("Cannot hash $file");
    return $h;
}

function plan(string $site, string $package, string $scope, string $work): void
{
    $m = json_decode(file_get_contents("$package/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    if (!in_array($scope, ['full', 'fix'], true)) throw new RuntimeException('Invalid scope');
    $paths = $scope === 'fix' ? $m['fix_files'] : $m['files'];
    foreach ($paths as $p) {
        $target = "$site/$p";
        $sha = is_file($target) ? digest($target) : '-';
        $expected = $scope === 'fix' ? digest("$work/merged/$p") : $m['sha256'][$p];
        if ($sha !== '-' && preserveExisting($p)) {
            $action = 'keep';
        } elseif ($sha === $expected) {
            $action = 'keep';
        } elseif ($sha !== '-' && $scope === 'full') {
            $bytes = file_get_contents($target);
            if ($bytes === false) throw new RuntimeException("Cannot read $p");
            $normal = hash('sha256', str_replace("\r\n", "\n", $bytes));
            if (!in_array($normal, $m['known_sources'][$p] ?? [], true)) {
                throw new RuntimeException("Customized/unknown code: $p. No overwrite. Try the default SmartRoute fix or review manually.");
            }
            $action = 'write';
        } else {
            $action = 'write';
        }
        echo "$action $sha $expected $p\n";
    }
}

try {
    if ($argc === 4 && $argv[1] === '--site-mount') {
        echo siteMount($argv[2], $argv[3]);
        exit(0);
    }
    if ($argc !== 5) throw new RuntimeException('Expected SITE PACKAGE SCOPE WORK');
    plan($argv[1], $argv[2], $argv[3], $argv[4]);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
