<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\GameRules;
use App\Service\RevealCalculator;
use App\Service\ScoreCalculator;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Landing page: pitch and rules of the game.
 *
 * The rules it displays are read from GameRules and the two calculators, never
 * recomputed here: the page has to announce the very same numbers the game will
 * actually apply.
 */
final class HomeController extends AbstractController
{
    public function __construct(
        private readonly GameRules $rules,
        private readonly RevealCalculator $revealCalculator,
        private readonly ScoreCalculator $scoreCalculator,
    ) {
    }

    /** @return array<string, mixed> */
    #[Route('/', name: 'app_home', methods: ['GET'])]
    #[Template('home/index.html.twig')]
    public function __invoke(): array
    {
        return [
            'round_duration' => $this->rules->roundDuration,
            'round_tiles' => $this->rules->roundTiles,
            'session_rounds' => $this->rules->roundsPerSession,
            'base_score' => $this->rules->baseScore,
            'reveal_interval' => $this->revealCalculator->interval(),
            'penalty_per_tile' => $this->scoreCalculator->penaltyPerTile(),
        ];
    }
}
