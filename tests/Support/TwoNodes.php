<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two nodes in one test: connections node_a and node_b, each its own SQLite
 * :memory: database with the same hand-declared tables (TestCase::declareTables,
 * foreign key included).
 *
 * onNode() makes one node's connection the default while a callback runs and
 * tags the shared recorder with that node, so everything published lands in
 * one ordered sequence (the chain). replayOnBoth() replays that whole
 * sequence, each node's own payloads included, in order, on both nodes, which
 * is how every node applies the chain.
 */
class TwoNodes
{
    public const A = 'node_a';
    public const B = 'node_b';

    public function __construct(public readonly RecordingMultiChain $chain)
    {
        foreach ([self::A, self::B] as $connection) {
            config(["database.connections.{$connection}" => TestCase::sqliteConnection()]);
            DB::purge($connection);
            TestCase::declareTables($connection);
        }
    }

    /** The connection name for 'a' or 'b'. */
    public static function connection(string $node): string
    {
        return match ($node) {
            'a'     => self::A,
            'b'     => self::B,
            default => throw new \InvalidArgumentException("No node {$node}"),
        };
    }

    /**
     * Run $fn with node $node's database as the default connection and the
     * recorder tagged with that node. Returns what $fn returns.
     */
    public function onNode(string $node, callable $fn): mixed
    {
        $previousConnection = DB::getDefaultConnection();
        $previousNode = $this->chain->node;

        DB::setDefaultConnection(self::connection($node));
        $this->chain->node = $node;

        try {
            return $fn();
        } finally {
            DB::setDefaultConnection($previousConnection);
            $this->chain->node = $previousNode;
        }
    }

    /** Replay the whole shared sequence, in order, on both nodes. */
    public function replayOnBoth(): void
    {
        $sequence = $this->chain->published;
        ReplicatesRows::replay($sequence, self::A);
        ReplicatesRows::replay($sequence, self::B);
    }
}
