<?php

namespace ClarionApp\ListsBackend\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The one text rule for a list's or an item's name: present, plain text
 * (a string of valid UTF-8), not blank, and at most 255 characters counted
 * as code points. Every value it accepts fits the VARCHAR(255) utf8mb4 name
 * column whole, so a name is never cut.
 */
final class PlainName implements ValidationRule
{
    public const ITEM = 'An item needs a name.';
    public const LIST = 'A list needs a name.';

    public const TOO_LONG = 'A name can be at most 255 characters.';
    public const NOT_PLAIN_TEXT = 'A name must be plain text.';

    public const MAX_CHARACTERS = 255;

    /** Checked when the field is missing too, so a missing name gets the same message as a blank one. */
    public bool $implicit = true;

    /** @param string $needsAName self::ITEM or self::LIST */
    public function __construct(private readonly string $needsAName = self::ITEM)
    {
    }

    public static function forItem(): self
    {
        return new self(self::ITEM);
    }

    public static function forList(): self
    {
        return new self(self::LIST);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $message = $this->refusal($value);
        if ($message !== null) {
            $fail($message);
        }
    }

    /** The refusal message for $value, or null when it is an acceptable name. */
    public function refusal(mixed $value): ?string
    {
        if ($value === null) {
            return $this->needsAName;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return self::NOT_PLAIN_TEXT;
        }
        if (trim($value) === '') {
            return $this->needsAName;
        }
        if (mb_strlen($value, 'UTF-8') > self::MAX_CHARACTERS) {
            return self::TOO_LONG;
        }

        return null;
    }
}
