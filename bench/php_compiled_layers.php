<?php

// Compares Classy for PHP built from YAML files with Classy built from a compiled layers file
// (Classy::compileLayers), in fresh PHP processes with CLI opcache on.
//
//   php -d opcache.enable_cli=1 bench/php_compiled_layers.php
//
// Setup, outside the timed region: writes the YAML layers to a temporary directory (the conformance
// fixture's engine file and a generated default file of COMPONENTS components), compiles them once
// (as a deploy step would), and warms opcache's file cache with one untimed process per mode.
// Each measured run is a fresh PHP process. It times Classy's construction plus the same first
// yass() lookup, with tailwindMerge off. Opcache in a CLI process has no shared memory between
// processes, so each process reads compiled scripts from opcache.file_cache, which stands in for
// PHP-FPM's shared memory. A process exits 1 when opcache is not active.
// Env: RUNS (default 30), COMPONENTS (default 300). With BENCH_OPCACHE=off, every process runs
// without opcache instead (the floor for hosts that turn opcache off); then no opcache check is made.
//
// On the compute pool (the "bulk" static PHP build has opcache; the default build has none):
//   jobq run --needs linux --dirty -- env POOL_PHP_BUILD=bulk bin/pool-job php -d opcache.enable_cli=1 bench/php_compiled_layers.php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use Tonksthebear\ClassyYaml\Classy;

define('WITH_OPCACHE', getenv('BENCH_OPCACHE') !== 'off');

const FIRST_LOOKUP = [['btn' => ['primary', 'lg']], ['card' => 'body'], ['component_150' => ['header' => 'md']]];

/** The child: one measurement in this process. Prints JSON. */
function measure(string $mode, string $dir, string $compiled): never
{
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    if (WITH_OPCACHE && (! is_array($status) || ! ($status['opcache_enabled'] ?? false) || ini_get('opcache.enable_cli') !== '1')) {
        fwrite(STDERR, "opcache is not active in this process (opcache.enable_cli=".var_export(ini_get('opcache.enable_cli'), true).")\n");
        exit(1);
    }
    $start = hrtime(true);
    $classy = $mode === 'yaml'
        ? new Classy($dir, ["$dir/engine.yml"], 'utility_classes.yml', tailwindMerge: false)
        : Classy::fromCompiledLayers($compiled, basePath: $dir, tailwindMerge: false);
    $classes = $classy->yass(...FIRST_LOOKUP);
    $elapsed = hrtime(true) - $start;
    echo json_encode(['ns' => $elapsed, 'classes' => $classes, 'opcache' => is_array($status) && ($status['opcache_enabled'] ?? false)]);
    exit(0);
}

if (($argv[1] ?? null) === '--measure') {
    measure($argv[2], $argv[3], $argv[4]);
}

if (WITH_OPCACHE && (! function_exists('opcache_get_status') || ini_get('opcache.enable_cli') !== '1')) {
    fwrite(STDERR, "Run with CLI opcache on: php -d opcache.enable_cli=1 bench/php_compiled_layers.php (this PHP has ".(extension_loaded('Zend OPcache') ? '' : 'no ')."opcache extension)\n");
    exit(1);
}

$runs = (int) (getenv('RUNS') ?: 30);
$components = (int) (getenv('COMPONENTS') ?: 300);

$dir = sys_get_temp_dir().'/classy-bench-'.bin2hex(random_bytes(6));
mkdir("$dir/opcache", 0700, true);
copy(__DIR__.'/../test/conformance/classy/components/engine.yml', "$dir/engine.yml");
$yaml = "btn:\n  base: \"inline-flex items-center rounded-md font-medium\"\n  primary: \"bg-blue-600 text-white hover:bg-blue-700\"\n  lg: \"px-6 py-3 text-lg\"\ncard:\n  base: \"rounded-lg border bg-white\"\n  body: \"p-6 space-y-4\"\n";
for ($i = 0; $i < $components; $i++) {
    $yaml .= "component_$i:\n  base: \"flex flex-col gap-$i\"\n";
    foreach (['header', 'body', 'footer', 'title', 'icon'] as $part) {
        $yaml .= "  $part:\n    base: \"text-sm text-gray-$i\"\n    sm: \"p-1 m-$i\"\n    md: \"p-2 m-$i\"\n    lg: [\"p-4\", \"m-$i\", \"rounded-$part\"]\n";
    }
}
file_put_contents("$dir/utility_classes.yml", $yaml);

// The deploy step, outside the timed region.
$compiled = "$dir/classy_layers.php";
Classy::compileLayers($compiled, basePath: $dir, engineFiles: ["$dir/engine.yml"], defaultFile: 'utility_classes.yml');

$run = function (string $mode) use ($dir, $compiled): array {
    $options = WITH_OPCACHE
        ? ['-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', "opcache.file_cache=$dir/opcache", '-d', 'opcache.validate_timestamps=0']
        : ['-d', 'opcache.enable_cli=0'];
    $command = [PHP_BINARY, ...$options, __FILE__, '--measure', $mode, $dir, $compiled];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    if (proc_close($process) !== 0) {
        fwrite(STDERR, "measure $mode failed: $err\n");
        exit(1);
    }

    return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
};

$results = [];
foreach (['yaml', 'compiled'] as $mode) {
    $run($mode); // warms opcache's file cache; not counted
    $times = [];
    $classes = null;
    for ($i = 0; $i < $runs; $i++) {
        $result = $run($mode);
        if ($result['opcache'] !== WITH_OPCACHE) {
            fwrite(STDERR, "$mode: opcache state differs from the requested one\n");
            exit(1);
        }
        $times[] = $result['ns'] / 1e6;
        $classes ??= $result['classes'];
        if ($result['classes'] !== $classes) {
            fwrite(STDERR, "$mode: the first lookup differs between runs\n");
            exit(1);
        }
    }
    sort($times);
    $results[$mode] = ['times' => $times, 'classes' => $classes];
}
if ($results['yaml']['classes'] !== $results['compiled']['classes']) {
    fwrite(STDERR, "the modes return different classes\n");
    exit(1);
}

$median = fn (array $t) => $t[intdiv(count($t), 2)];
printf(
    "PHP %s, %s\n",
    PHP_VERSION,
    WITH_OPCACHE ? 'opcache active in every measured process (opcache.enable_cli=1, opcache.file_cache)' : 'opcache off in every measured process',
);
printf("layers: engine %d bytes, default %d bytes (%d components); compiled file %d bytes\n", filesize("$dir/engine.yml"), filesize("$dir/utility_classes.yml"), $components, filesize($compiled));
printf("first lookup: %s\n", $results['yaml']['classes']);
printf("%d fresh processes per mode; construction + first yass(), tailwindMerge off, in ms\n", $runs);
foreach ($results as $mode => $result) {
    printf("  %-9s median %8.3f  min %8.3f  max %8.3f\n", $mode, $median($result['times']), $result['times'][0], end($result['times']));
}
printf("  speedup (median): %.1fx\n", $median($results['yaml']['times']) / $median($results['compiled']['times']));

$remove = function (string $path) use (&$remove) {
    if (is_dir($path)) {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $remove("$path/$entry");
        }
        rmdir($path);
    } else {
        unlink($path);
    }
};
$remove($dir);
