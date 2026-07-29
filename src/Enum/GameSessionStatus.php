<?php

declare(strict_types=1);

namespace App\Enum;

/** Lifecycle of a game session. */
enum GameSessionStatus: string
{
    case InProgress = 'in_progress';
    case Finished = 'finished';

    public function isOver(): bool
    {
        return self::InProgress !== $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::InProgress => 'En cours',
            self::Finished => 'Terminée',
        };
    }
}
