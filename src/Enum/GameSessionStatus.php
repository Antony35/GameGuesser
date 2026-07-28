<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Lifecycle of a game session.
 *
 * Backed by a string rather than an int so a raw SQL dump stays readable, and
 * mapped with enumType: Doctrine hydrates the case itself, the entity never
 * holds an arbitrary string.
 *
 * The README also plans an Abandoned status, for the purge of guest sessions in
 * batch 8. It is deliberately absent until something actually sets it: no SQL
 * constraint lists the accepted values, so adding the case later needs no
 * migration.
 */
enum GameSessionStatus: string
{
    case InProgress = 'in_progress';
    case Finished = 'finished';

    public function isOver(): bool
    {
        return self::InProgress !== $this;
    }

    /** Displayed to the player, hence French, like every other user-facing string. */
    public function label(): string
    {
        return match ($this) {
            self::InProgress => 'En cours',
            self::Finished => 'Terminée',
        };
    }
}
