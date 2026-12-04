<?php
// Stage the five SmartRoute files. Never bootstrap the site, run a migration, or write into the site.
declare(strict_types=1);

const TARGETS = [
    'scorer' => 'app/Services/SmartRoute/BehaviorTrustScorer.php',
    'telemetry' => 'app/Services/SmartRoute/TelemetryIngestService.php',
    'admin' => 'app/Http/Controllers/V1/Admin/SmartRouteController.php',
    'view' => 'resources/views/admin/smart-route.blade.php',
    'migration' => 'database/migrations/2026_12_05_000001_add_smartroute_probe_review.php',
];

// Intermediate release 116e8f1: compare complete regions, not version strings or marker comments.
const PRE_RESET_SCORER = 'b8220764b9e9f9446c46815dae6fbe48fe1ec63bf7f927a8296634c21e7b342e';
const PRE_RESET_TELEMETRY_TAIL = '110012f2fa67b1c1fd46e062ad3a3fee711c908222cbe000e27b66a07aad6032';

function lf(string $source): string
{
    return str_replace("\r\n", "\n", $source);
}

function readSource(string $root, string $relative, bool $optional = false): ?string
{
    $path = $root;
    foreach (explode('/', $relative) as $part) {
        $path .= DIRECTORY_SEPARATOR . $part;
        if (is_link($path)) {
            throw new RuntimeException("Refusing symlink in $relative");
        }
    }
    if ($optional && !file_exists($path)) {
        return null;
    }
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException("Missing or unreadable file: $relative");
    }
    $source = file_get_contents($path);
    if ($source === false || $source === '' || str_contains($source, "\0")) {
        throw new RuntimeException("Invalid source file: $relative");
    }
    return $source;
}

/**
 * A pattern locates a bounded region; the complete region must match the old or new bytes
 * (apart from CRLF). No fuzzy matches, and no reformatting of the surrounding site code.
 */
function region(string $source, string $pattern): array
{
    if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) !== 1) {
        throw new RuntimeException('Missing or ambiguous source region');
    }
    return $matches[0][0];
}

function mergeRegion(string $site, string $old, string $new, string $pattern, ?string $intermediate = null): string
{
    [$existing, $offset] = region($site, $pattern);
    [$before] = region($old, $pattern);
    [$after] = region($new, $pattern);
    $canonical = lf($existing);
    if ($canonical === lf($after)) {
        return $site;
    }
    if ($canonical !== lf($before) && hash('sha256', $canonical) !== $intermediate) {
        throw new RuntimeException('Local changes overlap the update');
    }
    $replacement = lf($after);
    if (str_contains($existing, "\r\n") && !str_contains(str_replace("\r\n", '', $existing), "\n")) {
        $replacement = str_replace("\n", "\r\n", $replacement);
    }
    return substr_replace($site, $replacement, $offset, strlen($existing));
}

function mergeSource(string $kind, string $site, string $old, string $new): string
{
    if ($kind === 'scorer') {
        return mergeRegion($site, $old, $new, '~\A.+\z~s', PRE_RESET_SCORER);
    }
    if ($kind === 'telemetry') {
        // Keep the site's session handling and aggregation, including its concurrency fixes.
        $site = mergeRegion($site, $old, $new, '~\A.*?(?=^    public function closeSession\()~ms');
        $site = mergeRegion($site, $old, $new,
            '~^    /\*\*\r?\n(?:     \* [^\n]*\n)+     \*/\r?\n    public function checkProbeAnomaly\(.*\z~ms',
            PRE_RESET_TELEMETRY_TAIL);
        if (substr_count($site, 'const MANUAL_PROBE_EVENTS') !== 1) {
            throw new RuntimeException('Conflicting manual probe constants');
        }
        return $site;
    }
    if ($kind === 'admin') {
        // Release and adjustment use the existing imports. Never replace the rest of a
        // brand's controller (ingress handling, account management, settings, and so on).
        foreach (['Illuminate\Support\Facades\DB', 'App\Models\SmartRoute\SrTrustProfile',
            'App\Models\SmartRoute\SrDeviceProfile', 'App\Models\SmartRoute\SrAuditLog',
            'Illuminate\Http\Request', 'App\Support\ApiResponse'] as $class) {
            region($site, '~^use ' . preg_quote($class, '~') . ';\r?$~m');
        }
        foreach (['adjustTrust', 'unblacklist'] as $method) {
            $site = mergeRegion($site, $old, $new, '~^    public function ' . $method . '\(.*?^    \}(?=\r?$)~ms');
        }
        $pattern = "~^ +\'trust\.level_changed\' => [^\n]*\n(?: +\'trust\.score_reset\' => [^\n]*\n)?~m";
    } else {
        $site = mergeRegion($site, $old, $new,
            '~^ +<input [^\n]*x-model\.number="cfg\.downgrade\.probe_anomaly_threshold"[^\n]*\n +<p class="hint">[^\n]*\n~m');
        $pattern = '~^ +<option value="trust\.level_changed">[^\n]*\n(?: +<option value="trust\.score_reset">[^\n]*\n)?~m';
    }
    $site = mergeRegion($site, $old, $new, $pattern);
    if (substr_count($site, 'trust.score_reset') !== 1) {
        throw new RuntimeException('Conflicting score reset labels');
    }
    return $site;
}

function directory(string $path): string
{
    $real = realpath($path);
    if ($real === false || !is_dir($real)) {
        throw new RuntimeException('An input or staging parent directory does not exist');
    }
    return $real;
}

function stage(string $site, string $package, string $output): void
{
    $site = directory($site);
    $package = directory($package);
    $name = basename($output);
    if ($name === '' || $name === '.' || $name === '..' || is_link($output)) {
        throw new RuntimeException('Invalid staging directory');
    }
    $output = directory(dirname($output)) . DIRECTORY_SEPARATOR . $name;
    if (file_exists($output)) {
        $output = directory($output);
        if (scandir($output) !== ['.', '..']) {
            throw new RuntimeException('Staging directory must be empty');
        }
    }
    foreach ([$site, directory($package . '/payload'), directory($package . '/reference')] as $input) {
        $prefix = rtrim($input, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strncasecmp($output . DIRECTORY_SEPARATOR, $prefix, strlen($prefix)) === 0) {
            throw new RuntimeException('Staging directory must be outside the site and source trees');
        }
    }

    $files = [];
    foreach (TARGETS as $kind => $relative) {
        try {
            $new = readSource($package, 'payload/' . $relative);
            $current = readSource($site, $relative, $kind === 'migration');
            if ($kind === 'migration') {
                if ($current !== null && lf($current) !== lf($new)) {
                    throw new RuntimeException('Existing migration differs from this package');
                }
                $merged = $current ?? $new;
            } else {
                $old = readSource($package, 'reference/' . $relative);
                $merged = mergeSource($kind, $current, $old, $new);
            }
            if ($kind !== 'view') {
                token_get_all($merged, TOKEN_PARSE);
            }
            $files[$relative] = $merged;
        } catch (Throwable $e) {
            throw new RuntimeException("$relative: " . $e->getMessage(), 0, $e);
        }
    }

    // All compatibility checks finished. Stage files only in a private, empty work directory.
    foreach ($files as $relative => $contents) {
        $path = $output . '/' . $relative;
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true)) {
            throw new RuntimeException('Could not create staging directory');
        }
        $stream = fopen($path, 'xb');
        if (!$stream || fwrite($stream, $contents) !== strlen($contents) || !fclose($stream)) {
            throw new RuntimeException("Unable to stage $relative");
        }
    }
}

try {
    $args = getopt('', ['site:', 'package:', 'output:']);
    foreach (['site', 'package', 'output'] as $arg) {
        if (!isset($args[$arg]) || !is_string($args[$arg]) || $args[$arg] === '') {
            throw new RuntimeException('Usage: php merge.php --site=DIR --package=DIR --output=DIR');
        }
    }
    stage($args['site'], $args['package'], $args['output']);
} catch (Throwable $e) {
    fwrite(STDERR, 'SmartRoute merge failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
