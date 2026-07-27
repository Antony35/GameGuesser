<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\GameRules;
use App\Service\RevealCalculator;
use App\Service\ScoreCalculator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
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

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('home/index.html.twig', [
            'round_duration' => $this->rules->roundDuration,
            'round_tiles' => $this->rules->roundTiles,
            'session_rounds' => $this->rules->roundsPerSession,
            'base_score' => $this->rules->baseScore,
            'reveal_interval' => $this->revealCalculator->interval(),
            'penalty_per_tile' => $this->scoreCalculator->penaltyPerTile(),
        ]);
    }
}
