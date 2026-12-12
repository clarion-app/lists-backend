<?php

namespace ClarionApp\ListsBackend\Items;

/**
 * Where a moved item goes: first, last, or immediately before or after
 * another item of the same list, named by its id.
 */
final class MovePlace
{
    private const FIRST = 'first';
    private const LAST = 'last';
    private const BEFORE = 'before';
    private const AFTER = 'after';

    private function __construct(
        private readonly string $kind,
        private readonly ?string $neighbourId = null,
    ) {
    }

    public static function first(): self
    {
        return new self(self::FIRST);
    }

    public static function last(): self
    {
        return new self(self::LAST);
    }

    public static function before(string $itemId): self
    {
        return new self(self::BEFORE, $itemId);
    }

    public static function after(string $itemId): self
    {
        return new self(self::AFTER, $itemId);
    }

    /**
     * The place a request names, or null unless it names exactly one in a
     * valid form: "to" with "first" or "last", or "before" or "after" with a
     * non-empty string. A key sent with null counts as sent. Other keys are
     * ignored.
     *
     * @param array<array-key, mixed> $input
     */
    public static function fromInput(array $input): ?self
    {
        $sent = array_values(array_filter(
            ['to', self::BEFORE, self::AFTER],
            fn (string $key) => array_key_exists($key, $input),
        ));
        if (count($sent) !== 1) {
            return null;
        }

        $key = $sent[0];
        $value = $input[$key];

        if ($key === 'to') {
            return match ($value) {
                self::FIRST => self::first(),
                self::LAST  => self::last(),
                default     => null,
            };
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        return $key === self::BEFORE ? self::before($value) : self::after($value);
    }

    /** The id of the item to go next to, or null for first and last. */
    public function neighbourId(): ?string
    {
        return $this->neighbourId;
    }

    /**
     * The index in $otherIds (the list's live items without the moved one,
     * in list order) before which the moved item goes.
     *
     * @param list<string> $otherIds
     */
    public function indexAmong(array $otherIds): int
    {
        return match ($this->kind) {
            self::FIRST  => 0,
            self::LAST   => count($otherIds),
            self::BEFORE => (int) array_search($this->neighbourId, $otherIds, true),
            self::AFTER  => (int) array_search($this->neighbourId, $otherIds, true) + 1,
        };
    }
}
