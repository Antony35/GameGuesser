<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\LeaderboardEntry;
use App\Entity\User;
use App\Repository\GameSessionRepository;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The public leaderboard.
 *
 * No access check at all: a visitor has to see what they are playing for. The
 * page shows nicknames and scores, nothing that belongs to an account — the
 * recap of somebody else's session stays behind the GameSessionVoter.
 *
 * #[CurrentUser] is nullable here, unlike ProfileController: an anonymous
 * visitor is expected, they simply get no line of their own.
 */
final class LeaderboardController extends AbstractController
{
    /**
     * Size of the podium. A display choice, not a rule of the game, so it stays
     * out of GameRules.
     */
    private const int TOP = 20;

    public function __construct(
        private readonly GameSessionRepository $sessions,
    ) {
    }

    /** @return array<string, mixed> */
    #[Route('/leaderboard', name: 'app_leaderboard', methods: ['GET'])]
    #[Template('leaderboard/index.html.twig')]
    public function __invoke(#[CurrentUser] ?User $user): array
    {
        $entries = $this->sessions->leaderboard(self::TOP);

        // Nothing to add for a visitor, nor for a player already on screen: the
        // lookup in the list already fetched saves the two queries entryFor()
        // costs.
        $outsideTop = null !== $user && !$this->appearsIn($entries, $user);
        $standing = $outsideTop ? $this->sessions->entryFor($user) : null;

        return [
            'entries' => $entries,
            // The "and you?" line, for a ranked player outside the top.
            'own_entry' => $standing,
            // Outside the top and holding no rank at all: they have never
            // finished a session, so they are not ranked last, they are not
            // ranked yet. Told apart here rather than in the template, where it
            // would be three conditions chained on app.user.
            'unranked' => $outsideTop && null === $standing,
        ];
    }

    /** @param list<LeaderboardEntry> $entries */
    private function appearsIn(array $entries, User $user): bool
    {
        // array_any(), PHP 8.4: the foreach it replaces existed only to carry a
        // return true out of a loop.
        return array_any($entries, static fn (LeaderboardEntry $entry): bool => $entry->userId === $user->id);
    }
}
