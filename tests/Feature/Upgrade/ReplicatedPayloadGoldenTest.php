<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\Support\UuidShape;
use Tests\TestCase;

/**
 * What the bridge publishes for lists and items, on the framework line the
 * suite runs on, equals what it published on Laravel 11 for the same writes
 * (tests/Fixtures/upgrade/replicated-payloads.json): for each step, the same
 * publications in the same order, each with the same stream, key, table and
 * every published column with the same value and JSON type.
 *
 * The clock is frozen at the capture instant, so times compare exactly; ids
 * are random on every run, so both sides are compared with each distinct id
 * replaced by its order of first appearance, and every id is checked to be a
 * random version 4 id.
 */
class ReplicatedPayloadGoldenTest extends TestCase
{
    use UpgradeScenarios;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        UpgradeFixtures::useFixedKey($app);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<array{step: string, publications: list<array{stream: string, key: string, entry: mixed}>}> */
    private static function publicationsOnly(array $steps): array
    {
        return array_map(fn (array $step) => [
            'step'         => $step['step'],
            'publications' => array_map(fn (array $p) => [
                'stream' => $p['stream'],
                'key'    => $p['key'],
                'entry'  => $p['entry'],
            ], $step['publications']),
        ], $steps);
    }

    #[Test]
    public function the_same_writes_publish_the_same_payloads_as_on_laravel_11(): void
    {
        $fixture = UpgradeFixtures::load('replicated-payloads.json');
        $actual = UpgradeFixtures::sortKeys($this->runReplicationScenario());

        [$expected, $fixtureIds] = UpgradeFixtures::normaliseIds(self::publicationsOnly($fixture['steps']));
        [$got, $ids] = UpgradeFixtures::normaliseIds(self::publicationsOnly($actual));

        $this->assertNotEmpty($fixtureIds, 'premise: the fixture holds ids');
        $this->assertSame(
            array_column($expected, 'step'),
            array_column($got, 'step'),
            'premise: the same steps ran'
        );
        foreach ($expected as $i => $step) {
            $this->assertSame($step, $got[$i], "step \"{$step['step']}\" publishes what it published on Laravel 11");
        }
        $this->assertCount(count($fixtureIds), $ids, 'as many distinct ids as on Laravel 11');

        $now = time();
        foreach ($ids as $id) {
            $this->assertSame(4, UuidShape::versionNibble($id), "{$id} is a version 4 id");
            $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$id} has the RFC 4122 variant");
        }

        foreach ($actual as $step) {
            foreach ($step['publications'] as $p) {
                foreach (['created_at', 'updated_at', 'deleted_at', 'done_at'] as $column) {
                    $value = $p['entry']['tableData'][$column] ?? null;
                    if ($value !== null) {
                        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value, "{$step['step']}: {$column} is written as Y-m-d H:i:s");
                    }
                }
            }
        }
    }
}
