<?php

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every PHP file under src/ loads on the framework line the tests run on. A
 * method whose signature no longer matches the framework class or interface
 * it overrides or implements is a fatal error when its class loads, whether
 * or not a test uses that class, so each file is loaded in its own PHP
 * process, with deprecations left out, and must end with exit 0 and nothing
 * on stderr.
 *
 * Files are found by name only:
 * - a file under a PSR-4 class name (ClarionApp\ListsBackend\ => src/) must
 *   declare that class;
 * - src/Migrations/*.php declare no named class (each returns an anonymous
 *   migration) and are required in the child, which must exit 0;
 * - src/Routes.php is left out: it uses $this->routePrefix and the Route
 *   facade, so it runs only inside the service provider's boot(), which
 *   every route test of the suite exercises;
 * - any other file fails the inventory so it is decided by hand.
 *
 * ListController extends the host's App\Http\Controllers\Controller, so the
 * child defines the same stub tests/TestCase.php defines before loading.
 *
 * Also: the __construct(), handle() and __invoke() parameters over every
 * src/ class that are typed with a class or interface and have a default
 * value, computed by reflection. The framework's container treats such
 * defaults differently on later lines; the decided list for this package
 * is empty.
 */
class EverySourceClassLoadsTest extends TestCase
{
    private const NAMESPACE = 'ClarionApp\\ListsBackend\\';

    private const EXCLUDED = ['src/Routes.php'];

    private const LOADER = <<<'PHP'
        require $argv[1];
        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }
        if ($argv[2] === 'class') {
            $class = $argv[3];
            $loaded = class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
            fwrite(STDOUT, $loaded ? 'loaded' : 'missing');
        } else {
            $migration = require $argv[3];
            fwrite(STDOUT, $migration instanceof Illuminate\Database\Migrations\Migration ? 'loaded' : 'not a migration');
        }
        PHP;

    private static function packageRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> every PHP file under src/, relative to the package root, sorted */
    private static function sourceFiles(): array
    {
        $root = self::packageRoot().'/src';
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = 'src/'.substr($file->getPathname(), strlen($root) + 1);
            }
        }
        sort($files);

        return $files;
    }

    private static function isMigration(string $relative): bool
    {
        return str_starts_with($relative, 'src/Migrations/');
    }

    /** @return array<string, string> relative path => class, for the files under a class name */
    private static function sourceClasses(): array
    {
        $classes = [];
        foreach (self::sourceFiles() as $relative) {
            if (self::isMigration($relative) || in_array($relative, self::EXCLUDED, true)) {
                continue;
            }
            $classes[$relative] = self::NAMESPACE.str_replace('/', '\\', substr($relative, 4, -4));
        }

        return $classes;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function loadableFiles(): array
    {
        $sets = [];
        foreach (self::sourceFiles() as $relative) {
            if (in_array($relative, self::EXCLUDED, true)) {
                continue;
            }
            $sets[$relative] = self::isMigration($relative)
                ? [$relative, 'migration', self::packageRoot().'/'.$relative]
                : [$relative, 'class', self::sourceClasses()[$relative]];
        }

        return $sets;
    }

    #[Test]
    public function src_holds_the_known_files(): void
    {
        $this->assertSame([
            'src/Controllers/ListController.php',
            'src/Http/ListResponses.php',
            'src/Http/Rules/PlainName.php',
            'src/Items/CheckMarks.php',
            'src/Items/CheckMarksNotSaved.php',
            'src/Items/DoneTime.php',
            'src/Items/ItemChanges.php',
            'src/Items/ItemListedTwice.php',
            'src/Items/ItemNotFound.php',
            'src/Items/ItemOrder.php',
            'src/Items/ItemWriter.php',
            'src/Items/ListCopier.php',
            'src/Items/ListLock.php',
            'src/Items/ListNotFound.php',
            'src/Items/MovePlace.php',
            'src/Items/NeighbourNotFound.php',
            'src/Items/WholeListSave.php',
            'src/ListsBackendServiceProvider.php',
            'src/Migrations/2024_07_12_000000_create_item_lists_table.php',
            'src/Migrations/2024_07_12_100000_create_items_table.php',
            'src/Migrations/2026_12_12_000000_add_position_to_lists_items_table.php',
            'src/Migrations/2026_12_13_000000_add_done_at_to_lists_items_table.php',
            'src/Models/Item.php',
            'src/Models/ItemList.php',
            'src/Routes.php',
        ], self::sourceFiles(), 'a new file under src/ is added to this inventory once it is decided how it loads');
    }

    #[Test]
    #[DataProvider('loadableFiles')]
    public function the_file_loads_in_its_own_process(string $relative, string $kind, string $target): void
    {
        [$exit, $stdout, $stderr] = self::loadInChild($kind, $target);

        $this->assertSame('', trim($stderr), "{$relative} loads with nothing on stderr");
        $this->assertSame(0, $exit, "{$relative} loads with exit 0");
        $this->assertSame('loaded', $stdout, $kind === 'class' ? "{$relative} declares {$target}" : "{$relative} returns a migration");
    }

    #[Test]
    public function no_constructor_handle_or_invoke_parameter_has_a_class_typed_default(): void
    {
        // Reflection loads the classes into this process, where a fatal
        // error would end the whole run, so only once each has loaded in a
        // child of its own.
        $unloadable = [];
        foreach (self::sourceClasses() as $relative => $class) {
            [$exit, $stdout, $stderr] = self::loadInChild('class', $class);
            if ($exit !== 0 || $stdout !== 'loaded' || trim($stderr) !== '') {
                $unloadable[] = $relative;
            }
        }
        $this->assertSame([], $unloadable, 'every src/ class loads in a child process first (see its own data set)');

        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }

        $found = [];
        foreach (self::sourceClasses() as $class) {
            $reflection = new \ReflectionClass($class);
            foreach (['__construct', 'handle', '__invoke'] as $name) {
                if (!$reflection->hasMethod($name)) {
                    continue;
                }
                $method = $reflection->getMethod($name);
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    if (!$parameter->isDefaultValueAvailable() || !self::hasClassType($parameter->getType())) {
                        continue;
                    }
                    $found[] = "{$class}::{$name}() \${$parameter->getName()}";
                }
            }
        }

        $this->assertSame([], $found);
    }

    /**
     * Loads one class, or requires one migration file, in a child PHP
     * process with deprecations left out.
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private static function loadInChild(string $kind, string $target): array
    {
        $reporting = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED;
        $command = [
            PHP_BINARY,
            '-d', 'error_reporting='.$reporting,
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
            '-r', self::LOADER,
            self::packageRoot().'/vendor/autoload.php',
            $kind,
            $target,
        ];

        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::packageRoot());
        if (!is_resource($process)) {
            return [-1, '', 'the child process could not be started'];
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private static function hasClassType(?\ReflectionType $type): bool
    {
        if ($type instanceof \ReflectionNamedType) {
            return !$type->isBuiltin();
        }
        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            foreach ($type->getTypes() as $inner) {
                if (self::hasClassType($inner)) {
                    return true;
                }
            }
        }

        return false;
    }
}
