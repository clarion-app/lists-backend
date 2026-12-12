<?php

namespace Tests\Support;

/**
 * Recording stand-in for the MultiChain service: the chain itself, as far as
 * the tests need one.
 *
 * Every publish is appended to one shared, ordered sequence, whichever node
 * published it (TwoNodes tags the publishing node before acting on it). That
 * sequence is the chain order every node later replays (ReplicatesRows).
 */
class RecordingMultiChain
{
    /**
     * @var list<array{stream: string, key: string, entry: array|null, raw: string, node: string}>
     */
    public array $published = [];

    /** The node publishing right now ('a', 'b', or 'local' outside TwoNodes). */
    public string $node = 'local';

    public function publish($stream, $key, $value)
    {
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

    public function reset(): void
    {
        $this->published = [];
    }

    /** The stream already exists. */
    public function liststreams($stream)
    {
        return [['name' => $stream]];
    }

    public function __call($method, $arguments)
    {
        return null;
    }
}
