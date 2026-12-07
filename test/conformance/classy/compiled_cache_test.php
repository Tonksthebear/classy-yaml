<?php

// Tests the compiled layers file of Classy for PHP (Classy::compileLayers, Classy::fromCompiledLayers
// and Classy::compiledLayersAreStale).
//   php test/conformance/classy/compiled_cache_test.php
// Each test writes its YAML files to a new temporary directory and removes it at the end.
// Prints one line per test and exits 1 when a test fails.

declare(strict_types=1);

require __DIR__.'/../../../vendor/autoload.php';

use Tonksthebear\ClassyYaml\Classy;
use Tonksthebear\ClassyYaml\InvalidKeyError;

final class TestFailure extends \RuntimeException
{
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new TestFailure($message);
    }
}

function same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new TestFailure(trim($message.' expected '.var_export($expected, true).', got '.var_export($actual, true)));
    }
}

function removeTree(string $path): void
{
    if (is_dir($path) && ! is_link($path)) {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            removeTree("$path/$entry");
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

/** A new temporary directory with the given files (relative path => contents). */
function fixture(array $files): string
{
    $dir = sys_get_temp_dir().'/classy-compiled-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    foreach ($files as $path => $contents) {
        write("$dir/$path", $contents);
    }

    return $dir;
}

/** Writes a file; a different size than before, so the file signature changes in the same second too. */
function write(string $path, string $contents): void
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    file_put_contents($path, $contents);
    clearstatcache(true, $path);
}

/** Reads Classy's private file cache. */
function fileCache(Classy $classy): array
{
    return (fn () => $this->fileCache)->call($classy);
}

const STATIC_FILES = [
    'engine/engine.yml' => "btn:\n  base: \"px-4\"\n  primary: \"bg-engine\"\n  danger: \"bg-red\"\n",
    'config/utility_classes.yml' => "btn:\n  primary: \"bg-default\"\ncard: \"rounded border\"\n",
    'config/extra.yml' => "badge: \"text-xs\"\n",
];

/** @return array{0: string, 1: string} the fixture directory and the compiled file */
function compiledFixture(array $files = STATIC_FILES, array $extraFiles = ['config/extra.yml']): array
{
    $dir = fixture($files);
    $compiled = "$dir/compiled/classy_layers.php";
    mkdir(dirname($compiled));
    Classy::compileLayers(
        $compiled,
        basePath: $dir,
        engineFiles: ["$dir/engine/engine.yml"],
        defaultFile: 'config/utility_classes.yml',
        extraFiles: $extraFiles,
    );

    return [$dir, $compiled];
}

function removeStaticSources(string $dir): void
{
    foreach (array_keys(STATIC_FILES) as $path) {
        unlink("$dir/$path");
    }
}

$tests = [];

$tests['zero static YAML reads: lookups work after the static YAML files are deleted'] = function () {
    [$dir, $compiled] = compiledFixture();
    try {
        removeStaticSources($dir);
        $classy = Classy::fromCompiledLayers($compiled, tailwindMerge: false);
        same('px-4 bg-default', $classy->yass(['btn' => 'primary']));
        same('px-4 bg-red', $classy->yass(['btn' => 'danger']));
        same('rounded border', $classy->yass('card'));
        same('text-xs', $classy->yass('badge'));
    } finally {
        removeTree($dir);
    }
};

$tests['default compiled load: no file cache entries, source edits and deletions are ignored'] = function () {
    [$dir, $compiled] = compiledFixture();
    try {
        foreach ([false, true] as $reloading) {
            $classy = Classy::fromCompiledLayers($compiled, basePath: $dir, reloading: $reloading, tailwindMerge: false);
            same('px-4 bg-default', $classy->yass(['btn' => 'primary']));
            same([], fileCache($classy), 'file cache after the first lookup:');

            write("$dir/config/utility_classes.yml", "btn:\n  primary: \"bg-edited-default-file\"\n");
            unlink("$dir/config/extra.yml");
            $classy->filesMayHaveChanged();
            same('px-4 bg-default', $classy->yass(['btn' => 'primary']));
            same('text-xs', $classy->yass('badge'));
            same([], fileCache($classy), 'file cache after the edit:');
            write("$dir/config/utility_classes.yml", STATIC_FILES['config/utility_classes.yml']);
            write("$dir/config/extra.yml", STATIC_FILES['config/extra.yml']);
        }
    } finally {
        removeTree($dir);
    }
};

$tests['relative classy_files paths resolve against the basePath of a compiled instance'] = function () {
    [$dir, $compiled] = compiledFixture();
    try {
        write("$dir/components/card.yml", "card: \"shadow\"\ntitle: \"font-bold\"\n");
        $classy = Classy::fromCompiledLayers($compiled, basePath: $dir, tailwindMerge: false);
        same('font-bold', $classy->yass('title', ['classy_files' => ['components/card.yml']]));
        same('shadow', $classy->yass('card', ['classy_files' => ['components/card.yml']]));
        same('font-bold', $classy->yass('title', ['classy_files' => ["$dir/components/card.yml"]]), 'absolute path:');
    } finally {
        removeTree($dir);
    }
};

$tests['compiled static layers survive a runtime component reload'] = function () {
    [$dir, $compiled] = compiledFixture();
    try {
        removeStaticSources($dir);
        write("$dir/components/alert.yml", "alert: \"bg-yellow\"\n");
        $classy = Classy::fromCompiledLayers($compiled, basePath: $dir, reloading: true, tailwindMerge: false);
        $args = [['btn' => 'primary'], 'alert', ['classy_files' => ['components/alert.yml']]];
        same('px-4 bg-default bg-yellow', $classy->yass(...$args));

        write("$dir/components/alert.yml", "alert: \"bg-orange-updated\"\n");
        $classy->filesMayHaveChanged();
        same('px-4 bg-default bg-orange-updated', $classy->yass(...$args));
        same('text-xs', $classy->yass('badge'));
    } finally {
        removeTree($dir);
    }
};

$tests['plain-array lookup: numeric string keys, nested empty mappings, empty list fallback'] = function () {
    $files = [
        'engine/engine.yml' => implode("\n", [
            'grid:',
            '  "0": "cols-zero"',
            '  "5":',
            '    big: "cols-five-big"',
            'outer:',
            '  inner:',
            '    x: "from-engine"',
            'btn:',
            '  primary: "bg-engine"',
            '  secondary: "bg-engine-secondary"',
            '',
        ]),
        'config/utility_classes.yml' => implode("\n", [
            'empty: {}',
            'outer:',
            '  inner: {}',
            'btn:',
            '  primary: ""',
            '  secondary:',
            '    - ""',
            '',
        ]),
        'config/extra.yml' => "badge: \"text-xs\"\n",
    ];
    [$dir, $compiled] = compiledFixture($files);
    try {
        $warnings = 0;
        $warn = function (InvalidKeyError $e) use (&$warnings) { $warnings++; };
        $fromYaml = new Classy($dir, ["$dir/engine/engine.yml"], 'config/utility_classes.yml', ['config/extra.yml'], tailwindMerge: false, warn: $warn);
        $fromCompiled = Classy::fromCompiledLayers($compiled, tailwindMerge: false, warn: $warn);
        $cases = [
            [['grid' => 0], 'cols-zero'],
            [['grid' => '0'], 'cols-zero'],
            [['grid' => ['5' => 'big']], 'cols-five-big'],
            [['outer' => 'inner'], ''],
            [['outer' => ['inner' => 'x']], 'from-engine'],
            ['empty', ''],
            [['empty' => 'missing'], ''],
            [['btn' => 'primary'], 'bg-engine'],
            [['btn' => 'secondary'], 'bg-engine-secondary'],
        ];
        foreach ($cases as [$arg, $want]) {
            same($want, $fromYaml->yass($arg), 'yaml '.json_encode($arg).':');
            same($want, $fromCompiled->yass($arg), 'compiled '.json_encode($arg).':');
        }
        same(0, $warnings, 'warnings:');
        // A path through a leaf is invalid in both modes; the parent path grid.0 still resolves.
        $throughLeaf = ['grid' => ['0' => 'x', 'y' => 'z']];
        same('cols-zero', $fromYaml->yass($throughLeaf), 'yaml through a leaf:');
        same(1, $warnings, 'yaml warnings through a leaf:');
        same('cols-zero', $fromCompiled->yass($throughLeaf), 'compiled through a leaf:');
        same(2, $warnings, 'compiled warnings through a leaf:');

        $source = file_get_contents($compiled);
        check(! str_contains($source, '__set_state') && ! str_contains($source, '(object)'), 'the compiled file creates no objects');
        $plain = true;
        $data = include $compiled;
        array_walk_recursive($data, function ($value) use (&$plain) {
            $plain = $plain && ($value === null || is_scalar($value));
        });
        check($plain, 'the compiled file holds only arrays and scalars');
    } finally {
        removeTree($dir);
    }
};

$tests['atomic write leaves no temporary file; a failed rename removes it'] = function () {
    [$dir, $compiled] = compiledFixture();
    try {
        same(['classy_layers.php'], array_values(array_diff(scandir(dirname($compiled)), ['.', '..'])));

        $target = "$dir/compiled/a_directory.php";
        mkdir($target);
        write("$target/keep", 'x');
        $threw = false;
        try {
            Classy::compileLayers($target, basePath: $dir, engineFiles: ["$dir/engine/engine.yml"]);
        } catch (\RuntimeException $e) {
            $threw = str_contains($e->getMessage(), 'cannot rename');
        }
        check($threw, 'compileLayers throws when rename() fails');
        same(['a_directory.php', 'classy_layers.php'], array_values(array_diff(scandir(dirname($compiled)), ['.', '..'])));
    } finally {
        removeTree($dir);
    }
};

$tests['staleness check: fresh, then stale on edit, deletion and creation'] = function () {
    [$dir, $compiled] = compiledFixture(extraFiles: ['config/extra.yml', 'config/later.yml']);
    $recompile = fn () => Classy::compileLayers(
        $compiled,
        basePath: $dir,
        engineFiles: ["$dir/engine/engine.yml"],
        defaultFile: 'config/utility_classes.yml',
        extraFiles: ['config/extra.yml', 'config/later.yml'],
    );
    try {
        same(false, Classy::compiledLayersAreStale($compiled), 'fresh:');

        write("$dir/config/utility_classes.yml", "card: \"edited and longer\"\n");
        same(true, Classy::compiledLayersAreStale($compiled), 'edited:');
        $recompile();
        same(false, Classy::compiledLayersAreStale($compiled), 'recompiled after the edit:');

        unlink("$dir/config/extra.yml");
        same(true, Classy::compiledLayersAreStale($compiled), 'deleted:');
        $recompile();
        same(false, Classy::compiledLayersAreStale($compiled), 'recompiled after the deletion:');

        write("$dir/config/later.yml", "later: \"new\"\n");
        same(true, Classy::compiledLayersAreStale($compiled), 'created:');
        $recompile();
        same(false, Classy::compiledLayersAreStale($compiled), 'recompiled after the creation:');
        same('new', Classy::fromCompiledLayers($compiled, tailwindMerge: false)->yass('later'));

        same(true, Classy::compiledLayersAreStale("$dir/compiled/missing.php"), 'missing compiled file:');
    } finally {
        removeTree($dir);
    }
};

$tests['YAML-backed reloading still works; resetCaches keeps compiled layers'] = function () {
    $dir = fixture(STATIC_FILES);
    try {
        $classy = new Classy($dir, ["$dir/engine/engine.yml"], 'config/utility_classes.yml', ['config/extra.yml'], reloading: true, tailwindMerge: false);
        same('px-4 bg-default', $classy->yass(['btn' => 'primary']));
        check(fileCache($classy) !== [], 'a YAML-backed instance caches its files');
        write("$dir/config/utility_classes.yml", "btn:\n  primary: \"bg-reloaded-default\"\n");
        same('px-4 bg-default', $classy->yass(['btn' => 'primary']), 'before filesMayHaveChanged:');
        $classy->filesMayHaveChanged();
        same('px-4 bg-reloaded-default', $classy->yass(['btn' => 'primary']), 'after filesMayHaveChanged:');
    } finally {
        removeTree($dir);
    }

    [$dir, $compiled] = compiledFixture();
    try {
        removeStaticSources($dir);
        $classy = Classy::fromCompiledLayers($compiled, basePath: $dir, reloading: true, tailwindMerge: false);
        same('px-4 bg-default', $classy->yass(['btn' => 'primary']));
        $generation = $classy->generation();
        $classy->resetCaches();
        $classy->resetCaches(files: true);
        check($classy->generation() > $generation, 'resetCaches invalidates the results');
        same('px-4 bg-default', $classy->yass(['btn' => 'primary']));
        same('rounded border', $classy->yass('card'));
        same([], fileCache($classy));
    } finally {
        removeTree($dir);
    }
};

$failed = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "ok      $name\n";
    } catch (\Throwable $e) {
        $failed++;
        echo "FAILED  $name\n        ".get_class($e).': '.$e->getMessage()."\n";
    }
}
echo count($tests).' tests, '.(count($tests) - $failed)." passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
