<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\TestCase;

/**
 * Items whose effective positions are equal (the same stored position; no
 * position and the same created_at; a stored position equal to another
 * item's derived one) are ordered by id, and that order does not depend on
 * the framework line: the rows of tests/Fixtures/upgrade/order-tie.json,
 * with the ids drawn on Laravel 11, inserted as they were, come back from
 * GET lists/{id} in the order Laravel 11 answered, and a clone of the list
 * keeps that order.
 */
class OrderTieFixtureTest extends TestCase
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
    public function tied_items_come_back_in_the_laravel_11_order_and_a_clone_keeps_it(): void
    {
        $fixture = UpgradeFixtures::load('order-tie.json');
        $rows = $fixture['rows'];

        // Premises: the fixture holds the ties it is about.
        $positions = array_count_values(array_map(fn (array $i) => (string) $i['position'], array_filter($rows['items'], fn (array $i) => $i['position'] !== null)));
        $this->assertContains(3, $positions, 'premise: three items share one stored position');
        $nulls = array_filter($rows['items'], fn (array $i) => $i['position'] === null);
        $this->assertCount(3, $nulls, 'premise: three items have no stored position');
        $this->assertCount(1, array_unique(array_column($nulls, 'created_at')), 'premise: and the same created_at');
        $this->assertNotSame(array_column($rows['items'], 'id'), $fixture['order'], 'premise: the order is not the insertion order');

        $result = $this->runOrderTieScenario($rows);

        $this->assertSame($fixture['order'], $result['order'], 'GET lists/{id} answers the Laravel 11 order');
        $this->assertSame($fixture['order_names'], $result['order_names']);
        $this->assertSame($fixture['clone_order_names'], $result['clone_order_names'], 'the clone keeps the Laravel 11 order');
        $this->assertSame($fixture['order_names'], $result['clone_order_names'], 'the clone keeps the source order');
    }
}
