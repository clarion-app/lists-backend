<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\Support\UuidShape;
use Tests\TestCase;

/**
 * Every route answers, on the framework line the suite runs on, what it
 * answered on Laravel 11 for the same requests
 * (tests/Fixtures/upgrade/responses.json): status, Content-Type and JSON
 * body, for successes, the fixed refusals and the not-found answers. Each
 * named route is reached once by its name and once by its path; the two
 * unnamed routes (clone, item removal) by path both times.
 *
 * The clock is frozen at the capture instant, so times compare exactly; ids
 * are compared by their order of first appearance.
 */
class ResponseGoldenTest extends TestCase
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

    /** @return array<string, array{0: bool}> */
    public static function reachedBy(): array
    {
        return ['by path' => [false], 'by route name' => [true]];
    }

    #[Test]
    #[DataProvider('reachedBy')]
    public function every_route_answers_as_on_laravel_11(bool $byName): void
    {
        $fixture = UpgradeFixtures::load('responses.json');
        $actual = UpgradeFixtures::sortKeys($this->runResponsesScenario($byName));

        [$expected, $fixtureIds] = UpgradeFixtures::normaliseIds($fixture['answers']);
        [$got, $ids] = UpgradeFixtures::normaliseIds($actual);

        $this->assertSame(array_column($expected, 'request'), array_column($got, 'request'), 'premise: the same requests were sent');
        foreach ($expected as $i => $answer) {
            $this->assertSame($answer, $got[$i], "{$answer['request']} answers as on Laravel 11");
        }
        $this->assertCount(count($fixtureIds), $ids, 'as many distinct ids as on Laravel 11');

        foreach ($ids as $id) {
            $this->assertSame(4, UuidShape::versionNibble($id), "{$id} is a version 4 id");
            $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$id} has the RFC 4122 variant");
        }
    }
}
