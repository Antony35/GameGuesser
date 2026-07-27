<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Landing page: pitch and rules of the game.
 */
final class HomeController extends AbstractController
{
    public function __construct(
        #[Autowire('%app.round.duration%')] private readonly int $roundDuration,
        #[Autowire('%app.round.tiles%')] private readonly int $roundTiles,
        #[Autowire('%app.session.rounds%')] private readonly int $sessionRounds,
        #[Autowire('%app.score.base%')] private readonly int $baseScore,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('home/index.html.twig', [
            'round_duration' => $this->roundDuration,
            'round_tiles' => $this->roundTiles,
            'session_rounds' => $this->sessionRounds,
            'base_score' => $this->baseScore,
            'penalty_per_tile' => intdiv($this->baseScore, $this->roundTiles),
        ]);
    }
}
