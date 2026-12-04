<?php
// php tests/Integration/SmartRouteBrandMergeSmoke.php
// Requires PHP 8 CLI and the three local Git revisions. No application or database access.
declare(strict_types=1);

const PATHS = [
    'scorer' => 'app/Services/SmartRoute/BehaviorTrustScorer.php',
    'telemetry' => 'app/Services/SmartRoute/TelemetryIngestService.php',
    'admin' => 'app/Http/Controllers/V1/Admin/SmartRouteController.php',
    'view' => 'resources/views/admin/smart-route.blade.php',
    'migration' => 'database/migrations/2026_12_05_000001_add_smartroute_probe_review.php',
];

function run(array $args, bool $success = true): string
{
    $proc = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $io, dirname(__DIR__, 2));
    if (!is_resource($proc)) throw new RuntimeException('Failed to run ' . $args[0]);
    $output = stream_get_contents($io[1]);
    $error = stream_get_contents($io[2]);
    fclose($io[1]);
    fclose($io[2]);
    if ((proc_close($proc) === 0) !== $success) {
        throw new RuntimeException('Unexpected result: ' . implode(' ', $args) . ' ' . $error);
    }
    return $output;
}

function writeFixture(string $directory, array $files): void
{
    foreach ($files as $key => $contents) {
        $path = $directory . '/' . PATHS[$key];
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
        if (file_put_contents($path, $contents) !== strlen($contents)) throw new RuntimeException($path);
    }
}

function readFixture(string $directory): array
{
    $result = [];
    foreach (PATHS as $key => $relative) {
        if (is_file("$directory/$relative")) $result[$key] = file_get_contents("$directory/$relative");
    }
    return $result;
}

function merge(string $package, string $site, string $output, bool $success = true): array
{
    $before = readFixture($site);
    run([PHP_BINARY, 'scripts/brand-upgrade/merge.php', "--site=$site", "--package=$package", "--output=$output"], $success);
    if (readFixture($site) !== $before) throw new RuntimeException('Input site changed');
    $files = readFixture($output);
    if ($success && count($files) !== 5) throw new RuntimeException('Incomplete staging directory');
    return $files;
}

function customize(array $files): array
{
    // Unrelated site-specific methods and markup must survive byte-for-byte.
    foreach (['admin' => '    public function fetch(', 'telemetry' => '    private function rebuildDailyAgg('] as $key => $anchor) {
        $files[$key] = str_replace($anchor, "    // brand customization\n" . $anchor, $files[$key], $count);
        if ($count !== 1) throw new RuntimeException("Unknown fixture: $key");
    }
    $files['view'] .= "<!-- brand footer -->\n";
    foreach (['scorer', 'telemetry', 'admin', 'view'] as $key) {
        $files[$key] = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $files[$key]));
    }
    $files['view'] .= "<!-- preserve mixed line endings -->\n";
    return $files;
}

function clean(string $directory): void
{
    foreach (new FilesystemIterator($directory) as $file) {
        if (!$file->isLink() && $file->isDir()) clean($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($directory);
}

$tmp = sys_get_temp_dir() . '/smartroute-merge-' . bin2hex(random_bytes(8));
if (!mkdir($tmp, 0700)) throw new RuntimeException('Cannot create private test directory');
try {
    foreach (['reference' => '3491503', 'intermediate' => '116e8f1', 'payload' => '6547c03'] as $label => $rev) {
        $files = [];
        foreach (PATHS as $key => $path) {
            if ($label === 'reference' && $key === 'migration') continue;
            $files[$key] = str_replace("\r\n", "\n", run(['git', 'show', "$rev:$path"]));
        }
        writeFixture("$tmp/$label", $files);
    }
    $expected = readFixture("$tmp/payload");
    foreach (['reference', 'intermediate', 'payload'] as $label) {
        if (merge($tmp, "$tmp/$label", "$tmp/out-$label") !== $expected) {
            throw new RuntimeException("Unexpected merge from $label");
        }
    }

    $old = readFixture("$tmp/reference");
    writeFixture("$tmp/site", customize($old));
    $result = merge($tmp, "$tmp/site", "$tmp/merged");
    if ($result !== customize($expected)) throw new RuntimeException('Lost brand customizations or line endings');
    if (merge($tmp, "$tmp/merged", "$tmp/repeated") !== $result) throw new RuntimeException('Non-idempotent merge');

    $conflicts = [
        'scorer' => $old['scorer'] . "// Custom scoring policy\n",
        'telemetry' => str_replace('probeCount >= 10', 'probeCount >= 11', $old['telemetry']),
        'admin' => str_replace('public function adjustTrust(Request $request)', 'public function adjustTrust($request)', $old['admin']),
        'view' => $old['view'] . "\n<option value=\"trust.score_reset\">Custom</option>\n",
        'migration' => $expected['migration'] . "// Local edit\n",
    ];
    foreach ($conflicts as $key => $contents) {
        writeFixture("$tmp/conflict-$key", [$key => $contents] + $old);
        merge($tmp, "$tmp/conflict-$key", "$tmp/rejected", false);
        if (file_exists("$tmp/rejected")) throw new RuntimeException("Partial staging after $key conflict");
    }
    merge($tmp, "$tmp/site", "$tmp/site/unsafe", false);
    merge($tmp, "$tmp/site", "$tmp/repeated", false);
    if (readFixture("$tmp/repeated") !== $result) throw new RuntimeException('Overwrote nonempty output');
    if (DIRECTORY_SEPARATOR === '/') {
        symlink("$tmp/site", "$tmp/alias");
        merge($tmp, "$tmp/site", "$tmp/alias/unsafe", false);
    }
    echo "PASS SmartRoute brand merge, protected regions, idempotence and staging isolation\n";
} finally {
    clean($tmp);
}
