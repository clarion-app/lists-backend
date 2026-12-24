<?php

namespace Tests\Support;

use Illuminate\Foundation\Application;
use PHPUnit\Framework\Assert;

/**
 * The fixtures captured on the framework line the package ran on before its
 * harness moved (Laravel 11), under tests/Fixtures/upgrade/, and what the
 * pins need to compare against them. Nothing here writes a file; only the
 * generator (tests/Fixtures/upgrade/GenerateUpgradeFixtures.php) does.
 */
final class UpgradeFixtures
{
    /** The instant the clock is frozen at while a fixture is captured, and while a pin replays it. */
    public const CAPTURE_INSTANT = '2026-12-23 12:34:56';

    /** A fixed application key for captures and pins (a test value, never a real key). */
    public const APP_KEY = 'base64:bGlzdHMtdXBncmFkZS1maXh0dXJlcy10ZXN0LWtleSE=';

    /** The framework line the fixtures were captured on. */
    public const CAPTURE_MAJOR = 11;

    public static function directory(): string
    {
        return dirname(__DIR__).'/Fixtures/upgrade';
    }

    /** The decoded fixture $name (e.g. 'responses.json'); fails loudly, with the path, when it is missing or unreadable. */
    public static function load(string $name): array
    {
        $path = self::directory().'/'.$name;
        if (! is_file($path)) {
            Assert::fail("The upgrade fixture {$path} is missing.");
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded)) {
            Assert::fail("The upgrade fixture {$path} is not a JSON object: ".json_last_error_msg());
        }

        return $decoded;
    }

    /** Use the fixed key. Called after the parent's environment setup, which draws a random one. */
    public static function useFixedKey(Application $app): void
    {
        $app['config']->set('app.key', self::APP_KEY);
    }

    public static function frameworkMajor(): int
    {
        return (int) explode('.', Application::VERSION)[0];
    }

    /** $value with every map's keys sorted, recursively (list order kept). */
    public static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $inner) {
            $value[$key] = self::sortKeys($inner);
        }

        return $value;
    }

    /**
     * $value with every string that is a whole UUID replaced by "<id N>", N
     * counting distinct ids in the order they first appear (depth first, in
     * order). Returns the replaced value and the ids in that order.
     *
     * @return array{0: mixed, 1: list<string>}
     */
    public static function normaliseIds(mixed $value): array
    {
        $ids = [];
        $replaced = self::replaceIds($value, $ids);

        return [$replaced, array_keys($ids)];
    }

    /** @param array<string, int> $ids */
    private static function replaceIds(mixed $value, array &$ids): mixed
    {
        if (is_string($value) && UuidShape::isUuid($value)) {
            $ids[$value] ??= count($ids) + 1;

            return '<id '.$ids[$value].'>';
        }
        if (is_array($value)) {
            foreach ($value as $key => $inner) {
                $value[$key] = self::replaceIds($inner, $ids);
            }
        }

        return $value;
    }
}
