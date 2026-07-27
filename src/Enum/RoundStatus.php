<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Lifecycle of a single round.
 *
 * Failed and Skipped are both worth zero point but are not the same event: one
 * is the timer running out, the other the player giving up. A boolean could not
 * tell them apart, and the distinction feeds the end of session recap.
 */
enum RoundStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Found = 'found';
    case Failed = 'failed';
    case Skipped = 'skipped';

    /** True once the round is closed and can no longer be answered. */
    public function isOver(): bool
    {
        return match ($this) {
            self::Pending, self::InProgress => false,
            self::Found, self::Failed, self::Skipped => true,
        };
    }

    /** User facing wording, hence in French. */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'À jouer',
            self::InProgress => 'En cours',
            self::Found => 'Trouvé',
            self::Failed => 'Temps écoulé',
            self::Skipped => 'Passé',
        };
    }
}
