<?php

namespace Tests\Unit\Upgrade;

use ClarionApp\ListsBackend\Items\ListLock;
use ClarionApp\ListsBackend\Items\ListNotFound;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The query ListLock issues to lock a list row, as each database's grammar
 * compiles it on the framework line the suite runs on: on MySQL and MariaDB
 * it ends in "for update"; SQLite has no row locks and compiles none.
 *
 * No database server is needed. The real ListLock::write() runs with the
 * connection under test as the default, in the connection's pretend mode
 * (queries are compiled and announced, never sent); the query is read from
 * the QueryExecuted event, as compiled, with its bindings apart. The MySQL and MariaDB
 * connections point at a local port nobody listens on, and are handed an
 * in-memory SQLite PDO for the transaction around the query, so any attempt
 * to open a socket would fail the test.
 */
class ListLockSqlTest extends TestCase
{
    private const LIST_ID = '6b1f6f47-2f4e-4b8a-9d2c-3e4f5a6b7c8d';

    private const TABLE = 'clarion_app_lists_item_lists';

    /** @return array<string, array{0: string, 1: string, 2: string}> connection, driver, expected SQL */
    public static function grammars(): array
    {
        $t = self::TABLE;

        return [
            'mysql' => ['lock_mysql', 'mysql', "select * from `{$t}` where `{$t}`.`id` = ? and `{$t}`.`deleted_at` is null limit 1 for update"],
            'mariadb' => ['lock_mariadb', 'mariadb', "select * from `{$t}` where `{$t}`.`id` = ? and `{$t}`.`deleted_at` is null limit 1 for update"],
            'sqlite' => ['sqlite', 'sqlite', "select * from \"{$t}\" where \"{$t}\".\"id\" = ? and \"{$t}\".\"deleted_at\" is null limit 1"],
        ];
    }

    private static function closedLocalPort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException("Could not reserve a local port: {$errstr}");
        }
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function connectionFor(string $name, string $driver): Connection
    {
        if ($driver !== 'sqlite') {
            config(["database.connections.{$name}" => [
                'driver'   => $driver,
                'host'     => '127.0.0.1',
                'port'     => self::closedLocalPort(),
                'database' => 'lists',
                'username' => 'nobody',
                'password' => '',
                'charset'  => 'utf8mb4',
                'prefix'   => '',
            ]]);
            DB::purge($name);
        }

        $connection = DB::connection($name);
        $this->assertSame($driver, $connection->getDriverName(), 'premise: the connection under test');

        if ($driver !== 'sqlite') {
            $pdo = new \PDO('sqlite::memory:');
            $connection->setPdo($pdo);
            $connection->setReadPdo($pdo);
        }

        return $connection;
    }

    #[Test]
    #[DataProvider('grammars')]
    public function the_list_lock_query_compiles_as_on_laravel_11(string $name, string $driver, string $expected): void
    {
        $connection = $this->connectionFor($name, $driver);
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($name);

        $notFound = false;
        $reached = false;
        $log = [];
        DB::listen(function (QueryExecuted $query) use (&$log) {
            $log[] = ['connection' => $query->connectionName, 'query' => $query->sql, 'bindings' => $query->bindings];
        });
        try {
            $connection->pretend(function () use (&$notFound, &$reached) {
                try {
                    app(ListLock::class)->write(self::LIST_ID, function () use (&$reached) {
                        $reached = true;
                    });
                } catch (ListNotFound) {
                    $notFound = true;
                }
            });
        } finally {
            DB::setDefaultConnection($previous);
        }

        $this->assertTrue($notFound, 'premise: the lock query ran (pretend mode finds no row) and ListLock refused the missing list');
        $this->assertFalse($reached);
        $this->assertCount(1, $log, 'ListLock issues one query');
        $this->assertSame($name, $log[0]['connection']);
        $this->assertSame($expected, $log[0]['query']);
        $this->assertSame([self::LIST_ID], $log[0]['bindings']);

        if ($driver === 'sqlite') {
            $this->assertStringNotContainsString('for update', $log[0]['query'], 'SQLite compiles no row lock');
        } else {
            $this->assertStringEndsWith(' for update', $log[0]['query'], "{$driver} locks the row");
        }
    }
}
