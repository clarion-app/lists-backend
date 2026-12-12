<?php

namespace ClarionApp\ListsBackend\Items;

/**
 * A change of check marks could not be written or published, and everything
 * it did was undone. The cause, already reported, is kept as the previous
 * exception; its text (which can name the chain service's host and port) is
 * never answered.
 */
final class CheckMarksNotSaved extends \RuntimeException
{
    public function __construct(\Throwable $previous)
    {
        parent::__construct('The change of check marks could not be saved.', 0, $previous);
    }
}
