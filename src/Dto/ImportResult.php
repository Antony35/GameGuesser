<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * The tally of one import run, shown identically by the console and the panel.
 *
 * Three outcomes and not the single `skipped` first sketched: an admin rerunning
 * an import needs to tell "you already had these 38" from "6 were unusable",
 * because only the second is worth acting on.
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

    /** Everything RAWG handed over, whether it reached the catalogue or not. */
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
     * A reason is recorded only when it says something an admin can act on.
     *
     * "No cover on RAWG" is the common case and would drown the recap in forty
     * identical lines; the count carries it.
     */
    public function recordRejected(?string $reason = null): void
    {
        ++$this->rejected;

        if (null !== $reason) {
            $this->errors[] = $reason;
        }
    }
}
