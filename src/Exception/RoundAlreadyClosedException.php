<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when an answer targets a round that is already over.
 *
 * This is what stops a player from replaying a round to improve their score:
 * the controller turns it into a 409.
 */
final class RoundAlreadyClosedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('This round is closed and cannot be answered again.');
    }
}
