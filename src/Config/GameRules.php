<?php

declare(strict_types=1);

namespace App\Config;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The five numbers the whole game is built on, as one injectable object.
 *
 * The parameters of config/services.yaml stay the source of truth; this is the
 * typed door to them, and the single place their invariants are checked.
 *
 * Nothing derived is stored here: penaltyPerTile belongs to ScoreCalculator and
 * interval() to RevealCalculator. This carries configuration, they carry rules.
 */
final readonly class GameRules
{
    public function __construct(
        #[Autowire('%app.round.duration%')] public int $roundDuration,
        #[Autowire('%app.round.tiles%')] public int $roundTiles,
        #[Autowire('%app.round.grace_period%')] public float $gracePeriod,
        #[Autowire('%app.score.base%')] public int $baseScore,
        #[Autowire('%app.session.rounds%')] public int $roundsPerSession,
    ) {
        if ($this->roundTiles < 1) {
            throw new \InvalidArgumentException('The reveal grid must hold at least one tile.');
        }

        if ($this->roundDuration < 1) {
            throw new \InvalidArgumentException('A round must last at least one second.');
        }

        if ($this->gracePeriod < 0) {
            throw new \InvalidArgumentException('The grace period cannot be negative.');
        }

        if ($this->baseScore < 0) {
            throw new \InvalidArgumentException('The base score cannot be negative.');
        }

        if ($this->roundsPerSession < 1) {
            throw new \InvalidArgumentException('A session must hold at least one round.');
        }
    }
}
