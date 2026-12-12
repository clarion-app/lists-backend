<?php

namespace Tests\Support;

use ClarionApp\EloquentMultiChainBridge\Commands\NewBlock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/**
 * Replays published payloads, in sequence order, on a database connection
 * through the real datastream:new-block command (the bridge's replication
 * path), one block per payload, as the chain delivers them to a node.
 */
class ReplicatesRows
{
    /**
     * Apply every entry of $sequence (RecordingMultiChain::$published entries
     * or raw JSON strings) on $connection, in order.
     *
     * @param list<array{raw: string}|string> $sequence
     */
    public static function replay(array $sequence, string $connection): void
    {
        foreach ($sequence as $entry) {
            self::applyRaw(is_array($entry) ? $entry['raw'] : $entry, $connection);
        }
    }

    /**
     * Apply one payload ({tableName, tableData} as JSON) on $connection and
     * assert the row it names is now present in its table.
     */
    public static function applyRaw(string $raw, string $connection): void
    {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($connection);

        try {
            $block = ['vout' => [['items' => [['data' => bin2hex($raw)]]]]];
            Artisan::registerCommand(app()->make(NewBlock::class));
            Assert::assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]), 'the block applied');

            $decoded = json_decode($raw, true);
            $table = (string) ($decoded['tableName'] ?? '');
            $id = $decoded['tableData']['id'] ?? null;
            if ($table !== '' && $id !== null) {
                Assert::assertNotNull(
                    DB::connection($connection)->table($table)->where('id', $id)->first(),
                    "the replicated row {$id} is present in {$table} on {$connection}"
                );
            }
        } finally {
            DB::setDefaultConnection($previous);
        }
    }
}
