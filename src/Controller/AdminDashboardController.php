<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\GameRepository;
use App\Repository\GameSessionRepository;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The landing page of the admin section: two aggregate queries, each written
 * where its entity lives, and nothing computed here.
 *
 * Nothing about registered accounts on purpose. Counting them would take a
 * UserRepository whose only method delegates to count([]), and "players who
 * finished a session" is the number that says whether the game is being played.
 */
final class AdminDashboardController extends AbstractController
{
    public function __construct(
        private readonly GameRepository $games,
        private readonly GameSessionRepository $sessions,
    ) {
    }

    /** @return array<string, mixed> */
    #[Route('/admin', name: 'app_admin_dashboard', methods: ['GET'])]
    #[Template('admin/dashboard.html.twig')]
    public function __invoke(): array
    {
        return [
            'catalogue' => $this->games->statistics(),
            'sessions' => $this->sessions->statistics(),
        ];
    }
}
