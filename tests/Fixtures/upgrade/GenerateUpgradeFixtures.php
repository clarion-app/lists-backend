<?php

namespace Tests\Fixtures\upgrade;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\TestCase;

/**
 * Writes the upgrade fixtures next to this file. Not a test: the file name
 * does not end in Test.php and no phpunit.xml suite lists this directory, so
 * `composer test` never runs it. Run one method at a time, by path, on
 * Laravel 11 only:
 *
 *   ./vendor/bin/phpunit tests/Fixtures/upgrade/GenerateUpgradeFixtures.php --filter replicated_payloads
 *   ./vendor/bin/phpunit tests/Fixtures/upgrade/GenerateUpgradeFixtures.php --filter responses
 *   ./vendor/bin/phpunit tests/Fixtures/upgrade/GenerateUpgradeFixtures.php --filter order_tie
 *
 * Regenerate only on Laravel 11, and only when a model gains a column;
 * never to make a pin pass.
 */
class GenerateUpgradeFixtures extends TestCase
{
    use UpgradeScenarios;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // PHP 8.6 reports a deprecation the first time the framework's array
        // session handler loads; load it once here with deprecations off so
        // the capture does not fail on it.
        $reporting = error_reporting();
        error_reporting($reporting & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        try {
            class_exists(\Illuminate\Session\ArraySessionHandler::class);
        } finally {
            error_reporting($reporting);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (UpgradeFixtures::frameworkMajor() !== UpgradeFixtures::CAPTURE_MAJOR) {
            $this->fail('The upgrade fixtures are captured on Laravel '.UpgradeFixtures::CAPTURE_MAJOR.' only; this is '.\Illuminate\Foundation\Application::VERSION.'.');
        }
    }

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
    public function replicated_payloads(): void
    {
        $this->write('replicated-payloads.json', [
            'captured_on' => \Illuminate\Foundation\Application::VERSION,
            'steps'       => $this->runReplicationScenario(),
        ]);
    }

    #[Test]
    public function responses(): void
    {
        $this->write('responses.json', [
            'captured_on' => \Illuminate\Foundation\Application::VERSION,
            'answers'     => $this->runResponsesScenario(false),
        ]);
    }

    #[Test]
    public function order_tie(): void
    {
        $rows = self::tieRows(self::drawIds(9));

        $this->write('order-tie.json', [
            'captured_on' => \Illuminate\Foundation\Application::VERSION,
            'rows'        => $rows,
        ] + $this->runOrderTieScenario($rows));
    }

    private function write(string $name, array $data): void
    {
        $json = json_encode(UpgradeFixtures::sortKeys($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $path = UpgradeFixtures::directory().'/'.$name;
        file_put_contents($path, $json."\n");
        $this->assertFileExists($path);
    }
}
