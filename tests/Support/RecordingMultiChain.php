<?php

namespace Tests\Support;

use ClarionApp\MultiChain\MultiChainClient;

/**
 * Recording stand-in for the MultiChain service: the chain itself, as far as
 * the tests need one.
 *
 * Every publish is appended to one shared, ordered sequence, whichever node
 * published it (TwoNodes tags the publishing node before acting on it). That
 * sequence is the chain order every node later replays (ReplicatesRows).
 *
 * It can also make the chain unreachable for chosen publications
 * (failPublishFrom()). Every chainUpdate() of a bridged model starts with
 * exactly one liststreams call (getModelStream() -> createStream()), so
 * liststreams calls count the chainUpdate()s. Every call a failing
 * chainUpdate() makes (liststreams, create, subscribe, publish) goes to a
 * real MultiChainClient pointed at a local port nobody listens on, so the
 * failure is the real client's, in the shape production sees: the real
 * liststreams fails, createStream() calls the real create, whose raw
 * "Could not connect to 127.0.0.1:<port>" escapes before publish is reached.
 * Nothing of a failed chainUpdate() is recorded.
 */
class RecordingMultiChain
{
    /**
     * @var list<array{stream: string, key: string, entry: array|null, raw: string, node: string}>
     */
    public array $published = [];

    /** The node publishing right now ('a', 'b', or 'local' outside TwoNodes). */
    public string $node = 'local';

    /** chainUpdate()s begun so far (liststreams calls). */
    private int $chainUpdates = 0;

    /** The 1-based index (in $chainUpdates) of the first failing chainUpdate(), or null. */
    private ?int $failingFrom = null;

    /** Whether every chainUpdate() after the first failing one fails too. */
    private bool $failingLater = false;

    /** The real client every call of a failing chainUpdate() goes to. */
    private ?MultiChainClient $unreachable = null;

    /** The closed local port the real client is pointed at. */
    private ?int $closedPort = null;

    /**
     * Make the $k-th chainUpdate() from now (1-based) fail through the real
     * client, and with $andLater every chainUpdate() after it as well.
     */
    public function failPublishFrom(int $k, bool $andLater = false): void
    {
        if ($k < 1) {
            throw new \InvalidArgumentException('chainUpdate()s are counted from 1.');
        }

        $this->failingFrom = $this->chainUpdates + $k;
        $this->failingLater = $andLater;
        $this->closedPort ??= self::closedLocalPort();
        $this->unreachable ??= new MultiChainClient('127.0.0.1', $this->closedPort, 'test', 'test');
    }

    /** The local port the failing calls are sent to (nobody listens on it). */
    public function closedPort(): ?int
    {
        return $this->closedPort;
    }

    /** Whether the chainUpdate() under way is one that fails. */
    private function failing(): bool
    {
        if ($this->failingFrom === null) {
            return false;
        }

        return $this->failingLater
            ? $this->chainUpdates >= $this->failingFrom
            : $this->chainUpdates === $this->failingFrom;
    }

    /** A port on 127.0.0.1 that was free a moment ago and is closed now. */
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

    public function publish($stream, $key, $value)
    {
        if ($this->failing()) {
            return $this->unreachable->publish($stream, $key, $value);
        }

        $json = @hex2bin((string) $value);
        $entry = $json === false ? null : json_decode($json, true);

        $this->published[] = [
            'stream' => (string) $stream,
            'key'    => (string) $key,
            'entry'  => is_array($entry) ? $entry : null,
            'raw'    => $json === false ? (string) $value : $json,
            'node'   => $this->node,
        ];

        return 'test-txid';
    }

    /** @return list<array> the decoded payloads ({tableName, tableData}) for one table, in order */
    public function payloadsForTable(string $table): array
    {
        return array_values(array_map(
            fn (array $p) => $p['entry'],
            array_filter($this->published, fn (array $p) => ($p['entry']['tableName'] ?? null) === $table)
        ));
    }

    /** @return list<array> every decoded payload, in order */
    public function payloads(): array
    {
        return array_map(fn (array $p) => $p['entry'], $this->published);
    }

    public function count(): int
    {
        return count($this->published);
    }

    /** Forget what was published, and any failure asked for. */
    public function reset(): void
    {
        $this->published = [];
        $this->failingFrom = null;
        $this->failingLater = false;
    }

    /** The stream already exists. Each call begins one chainUpdate(). */
    public function liststreams($stream)
    {
        $this->chainUpdates++;

        if ($this->failing()) {
            return $this->unreachable->liststreams($stream);
        }

        return [['name' => $stream]];
    }

    public function __call($method, $arguments)
    {
        if ($this->failing()) {
            return $this->unreachable->{$method}(...$arguments);
        }

        return null;
    }
}
