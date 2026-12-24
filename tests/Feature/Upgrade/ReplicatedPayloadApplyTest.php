<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReplicatesRows;
use Tests\Support\TwoNodes;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\TestCase;

/**
 * A node on the framework line the suite runs on applies payloads published
 * on Laravel 11 (tests/Fixtures/upgrade/replicated-payloads.json) through
 * the bridge's real receive path (datastream:new-block) and ends up, after
 * each step, with exactly the rows a Laravel 11 node had; and payloads
 * published now, applied the same way, leave the same rows.
 */
class ReplicatedPayloadApplyTest extends TestCase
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

    #[Test]
    public function payloads_published_on_laravel_11_leave_the_rows_a_laravel_11_node_had(): void
    {
        $fixture = UpgradeFixtures::load('replicated-payloads.json');
        $this->assertNotEmpty($fixture['steps'], 'premise: the fixture holds steps');

        // A fresh receiving node, nothing applied yet.
        new TwoNodes($this->enableRecordingBridge());

        $seen = [];
        foreach ($fixture['steps'] as $step) {
            $this->assertNotSame([], $step['publications'], "premise: step \"{$step['step']}\" published something");
            foreach ($step['publications'] as $p) {
                ReplicatesRows::applyRaw($p['raw'], TwoNodes::B);
                $seen[$p['key']] ??= count($seen);
            }

            $this->assertSame(
                $step['receiver'],
                UpgradeFixtures::sortKeys(self::receiverRows(TwoNodes::B, array_keys($seen))),
                "after step \"{$step['step']}\" the receiving node holds the rows a Laravel 11 node held"
            );
        }
    }

    #[Test]
    public function payloads_published_now_leave_the_same_rows(): void
    {
        $fixture = UpgradeFixtures::load('replicated-payloads.json');
        $actual = UpgradeFixtures::sortKeys($this->runReplicationScenario());

        [$expected] = UpgradeFixtures::normaliseIds(array_map(fn (array $s) => ['step' => $s['step'], 'receiver' => $s['receiver']], $fixture['steps']));
        [$got] = UpgradeFixtures::normaliseIds(array_map(fn (array $s) => ['step' => $s['step'], 'receiver' => $s['receiver']], $actual));

        $this->assertSame(array_column($expected, 'step'), array_column($got, 'step'), 'premise: the same steps ran');
        foreach ($expected as $i => $step) {
            $this->assertSame($step, $got[$i], "after step \"{$step['step']}\" the receiving node holds the same rows");
        }
    }
}
