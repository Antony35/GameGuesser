<?php

declare(strict_types=1);

namespace App\Config;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The five numbers the whole game is built on, as a single injectable object.
 *
 * They live in the parameters of config/services.yaml, which stay the source of
 * truth; this class is only the typed door to them. Injecting the parameters one
 * by one meant four classes repeating the same #[Autowire] lines and two of them
 * validating the very same invariant — so the grid size could be rejected by one
 * service and accepted by another depending on which one was built first.
 *
 * Nothing derived is stored here: penaltyPerTile belongs to ScoreCalculator and
 * interval() to RevealCalculator. This object carries configuration, the
 * calculators carry the rules.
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
