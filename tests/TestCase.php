<?php

namespace Tests;

use ClarionApp\Backend\Models\User;
use ClarionApp\ListsBackend\ListsBackendServiceProvider;
use ClarionApp\ListsBackend\Models\Item;
use ClarionApp\ListsBackend\Models\ItemList;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Tests\Support\RecordingMultiChain;

/**
 * Fast-suite base: SQLite :memory:, bridge disabled by default.
 *
 * No migration is ever run here. Every table is declared by hand in
 * declareTables(); the two lists tables must stay identical, column for
 * column, to the package migrations in src/Migrations, including the items
 * table's foreign key to the lists table (ON DELETE CASCADE). SQLite foreign
 * keys are on, as on MariaDB, so replicated payloads must be applied in chain
 * order (a list before its items).
 */
abstract class TestCase extends BaseTestCase
{
    /** The data stream names a node's registry holds for the two bridged models. */
    public const LIST_STREAM = 'clarion-app-lists-item-lists';
    public const ITEM_STREAM = 'clarion-app-lists-items';

    /** The package's route prefix (from composer.json extra.clarion.app-name). */
    public const PREFIX = '/api/clarion-app/lists';

    protected function getPackageProviders($app): array
    {
        return [
            ListsBackendServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', self::sqliteConnection());

        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        // Bridge disabled by default; tests opt in with enableRecordingBridge().
        $app['config']->set('eloquent-multichain-bridge.disabled', true);

        // Session-driver api guard so actingAs() satisfies auth:api.
        $app['config']->set('auth.defaults.guard', 'api');
        $app['config']->set('auth.guards.api', [
            'driver'   => 'session',
            'provider' => 'users',
        ]);
        $app['config']->set('auth.providers.users', [
            'driver' => 'eloquent',
            'model'  => User::class,
        ]);
    }

    protected function defineEnvironment($app): void
    {
        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }

        // No-op MultiChain service.
        $app->singleton('multichain', function () {
            return new class {
                public function __call($method, $arguments) { return null; }
                public function publish($stream, $key, $value) { return 'stub-txid'; }
                public function liststreams($stream) { return [['name' => $stream]]; }
            };
        });
    }

    protected function defineDatabaseMigrations(): void
    {
        self::declareTables(null);
    }

    /** One SQLite :memory: connection with foreign keys enforced. */
    public static function sqliteConnection(): array
    {
        return [
            'driver'                  => 'sqlite',
            'database'                => ':memory:',
            'prefix'                  => '',
            'foreign_key_constraints' => true,
        ];
    }

    /**
     * Declare every table the package touches on $connection (null = the
     * default connection) and register the two bridged models' data streams,
     * as a node's registry holds them, so the real getModelStream() path runs.
     */
    public static function declareTables(?string $connection): void
    {
        $schema = Schema::connection($connection);

        $schema->create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        // As the bridge's own migration declares it.
        $schema->create('data_stream_registries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->timestamps();
            $table->softDeletes();
            $table->uuid('data_stream');
            $table->string('class_name');
        });

        // Column for column, src/Migrations/2024_07_12_000000_create_item_lists_table.php.
        $schema->create('clarion_app_lists_item_lists', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        // Column for column, src/Migrations/2024_07_12_100000_create_items_table.php
        // plus 2026_12_12_000000_add_position_to_lists_items_table.php
        // plus 2026_12_13_000000_add_done_at_to_lists_items_table.php.
        $schema->create('clarion_app_lists_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('item_list_id');
            $table->string('name');
            $table->bigInteger('position')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('item_list_id')->references('id')->on('clarion_app_lists_item_lists')->onDelete('cascade');
        });

        $now = '2026-01-01 00:00:00';
        DB::connection($connection)->table('data_stream_registries')->insert([
            [
                'id'          => (string) Str::uuid(),
                'data_stream' => self::LIST_STREAM,
                'class_name'  => ItemList::class,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => (string) Str::uuid(),
                'data_stream' => self::ITEM_STREAM,
                'class_name'  => Item::class,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
        ]);
    }

    /**
     * Turn the bridge on with a recording stand-in in place of MultiChain.
     */
    public function enableRecordingBridge(?RecordingMultiChain $recorder = null): RecordingMultiChain
    {
        $recorder ??= new RecordingMultiChain();
        $this->app->instance('multichain', $recorder);
        // The facade caches the resolved instance.
        \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
        config(['eloquent-multichain-bridge.disabled' => false]);

        return $recorder;
    }

    /** A user that is never written to the database (the session guard keeps the instance). */
    protected function makeUser(): User
    {
        $user = new User();
        $user->forceFill([
            'id'    => (string) Str::uuid(),
            'name'  => 'Test User',
            'email' => Str::random(10).'@example.test',
        ]);

        return $user;
    }

    /** Act as a signed-in person. */
    protected function signIn(): User
    {
        $user = $this->makeUser();
        $this->actingAs($user, 'api');

        return $user;
    }

    /** The package's API URL for $path. */
    protected function api(string $path): string
    {
        return self::PREFIX.$path;
    }
}
