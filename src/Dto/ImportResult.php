<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * The tally of one import run, shown identically by the console and the panel.
 *
 * Mutable where most DTOs of this project are readonly, and for the same reason
 * GameSession is: it is filled one game at a time, so it owns the transitions
 * instead of exposing counters anyone could set. `private(set)` is what makes
 * that hold — the values are read everywhere and written only from here.
 *
 * Three outcomes rather than the single `skipped` the spec first sketched: an
 * admin who reruns an import needs to tell "you already had these 38" from "6
 * were unusable", because only the second one is worth acting on.
 */
final class ImportResult
{
    /** Games that did not exist and now do. */
    public private(set) int $created = 0;

    /** Games already in the catalogue. Their gaps may have been filled in. */
    public private(set) int $duplicates = 0;

    /** Games RAWG offered but that cannot be played: no cover, or invalid data. */
    public private(set) int $rejected = 0;

    /** @var list<string> Human-readable reasons, shown as-is to the admin. */
    public private(set) array $errors = [];

    /** Everything RAWG handed over, which is what --limit actually bounds. */
    public int $examined {
        get => $this->created + $this->duplicates + $this->rejected;
    }

    public function recordCreated(): void
    {
        ++$this->created;
    }

    public function recordDuplicate(): void
    {
        ++$this->duplicates;
    }

    /**
     * A reason is only recorded when it says something an admin can act on.
     *
     * "No cover on RAWG" is the common case and would drown the recap in forty
     * identical lines; the count carries it. A validation failure, on the other
     * hand, names a specific game and is worth reading.
     */
    public function recordRejected(?string $reason = null): void
    {
        ++$this->rejected;

        if (null !== $reason) {
            $this->errors[] = $reason;
        }
    }
}
