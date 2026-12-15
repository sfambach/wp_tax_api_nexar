<?php declare(strict_types=1);

/**
 * Loads the plugin file the way WordPress does when this module comes before the modeller (alphabetical order):
 * no modeller class is known yet. Neither loading the file nor plugins_loaded without the modeller may end in a fatal error.
 * ⚠️ *Why: on 26.11.2026 a class constant naming the modeller's rights table, resolved by `new self()` at load, took the
 * whole site down («Class not found» on every page).*
 */

define('ABSPATH', __DIR__ . '/');

$hooks = [];
function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool { global $hooks; $hooks[$hook][$priority][] = $callback; return true; }
function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): bool { return add_action($hook, $callback, $priority, $args); }
function esc_html__(string $text, string $domain = 'default'): string { return $text; }
function esc_html(string $text): string { return $text; }
function __(string $text, string $domain = 'default'): string { return $text; }
function load_plugin_textdomain(string $domain, bool|string $deprecated = false, string|false $path = false): bool { return true; }
function plugin_basename(string $file): string { return basename($file); }

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

// Forget every Taxmod class the dev install brings: the modeller is not loaded yet.
foreach (Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
    $map = new ReflectionProperty($loader, 'classMap');
    $map->setValue($loader, array_filter($map->getValue($loader), static fn (string $class): bool => ! str_starts_with($class, 'Taxmod\\'), ARRAY_FILTER_USE_KEY));
    foreach (['prefixDirsPsr4', 'prefixLengthsPsr4'] as $name) {
        $property = new ReflectionProperty($loader, $name);
        $value = $property->getValue($loader);
        unset($value['Taxmod\\Core\\'], $value['Taxmod\\WordPress\\'], $value['Taxmod\\']);
        if (isset($value['T'])) {
            unset($value['T']['Taxmod\\Core\\'], $value['T']['Taxmod\\WordPress\\'], $value['T']['Taxmod\\']);
        }
        $property->setValue($loader, $value);
    }
}

$failed = 0;
$check = static function (string $what, callable $step) use (&$failed): void {
    try {
        $step();
        echo "  OK   {$what}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  FAIL {$what} — " . $e::class . ': ' . $e->getMessage() . "\n";
    }
};

$main = glob($root . '/*.php');
$file = array_values(array_filter($main, static fn (string $f): bool => str_contains((string) file_get_contents($f, false, null, 0, 600), 'Plugin Name:')))[0];

$check('the plugin file loads before the modeller', static function () use ($file): void { require $file; });
$check('plugins_loaded without the modeller', static function (): void {
    global $hooks;
    $run = $hooks['plugins_loaded'] ?? [];
    ksort($run);
    foreach ($run as $callbacks) {
        foreach ($callbacks as $callback) {
            $callback();
        }
    }
});

// U3 (W1-07): one constant names the oldest modeller this release stands on — the gate asks it and the notice names it, so a
// raised gate can never leave the notice naming an older version (Fertigung said 0.2.261 while it asked 0.2.320).
$minimum = null;
$check('one constant MIN_MODELLER names the oldest modeller', static function () use ($root, &$minimum): void {
    $hits = array_filter(explode("\n", (string) shell_exec('grep -rhoE "const MIN_MODELLER *= *\'[0-9.]+\'" ' . escapeshellarg($root . '/src'))));
    if (count($hits) !== 1 || ! preg_match("/'([0-9.]+)'/", reset($hits), $m)) {
        throw new RuntimeException(count($hits) . ' declarations of MIN_MODELLER');
    }
    $minimum = $m[1];
});
$check('no written-out comparison with the modeller version asks more than MIN_MODELLER', static function () use ($root, &$minimum): void {
    $hits = array_filter(explode("\n", (string) shell_exec('grep -rnE "Plugin::VERSION, *\'[0-9.]+\'" ' . escapeshellarg($root . '/src') . ' ' . escapeshellarg($root) . '/*.php')));
    $over = array_filter($hits, static fn (string $hit): bool => preg_match("/Plugin::VERSION, *'([0-9.]+)'/", $hit, $m) === 1 && version_compare($m[1], $minimum ?? '0', '>='));
    if ($over !== []) {
        throw new RuntimeException(implode("\n", $over));
    }
});
$check('no text names the modeller version as a written-out number', static function () use ($root): void {
    $hits = trim((string) shell_exec('grep -rnE "Taxonomy Modeller (ab|from) [0-9]|Modeller [0-9.]+ or later" ' . escapeshellarg($root . '/src') . ' ' . escapeshellarg($root) . '/*.php'));
    if ($hits !== '') {
        throw new RuntimeException($hits);
    }
});
$check('without the modeller the notice names MIN_MODELLER', static function () use (&$minimum): void {
    global $hooks;
    $run = $hooks['admin_notices'] ?? [];
    ksort($run);
    ob_start();
    foreach ($run as $callbacks) {
        foreach ($callbacks as $callback) {
            $callback();
        }
    }
    $notice = (string) ob_get_clean();
    if ($minimum === null || ! str_contains($notice, $minimum)) {
        throw new RuntimeException('notice «' . strip_tags($notice) . '» does not name ' . ($minimum ?? '?'));
    }
});

echo $failed === 0 ? "load-order-check: green\n" : "load-order-check: {$failed} red\n";
exit($failed === 0 ? 0 : 1);
