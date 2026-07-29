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
 * The public leaderboard: no access check, a visitor has to see what they are
 * playing for. Nicknames and scores only — someone else's recap stays behind the
 * GameSessionVoter.
 */
final class LeaderboardController extends AbstractController
{
    /** A display choice, not a rule of the game, so it stays out of GameRules. */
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
        // lookup in the fetched list saves the two queries entryFor() costs.
        $outsideTop = null !== $user && !$this->appearsIn($entries, $user);
        $standing = $outsideTop ? $this->sessions->entryFor($user) : null;

        return [
            'entries' => $entries,
            /* The "and you?" line, for a ranked player outside the top. */
            'own_entry' => $standing,
            // Outside the top and holding no rank at all: never finished a
            // session. Told apart here rather than as three chained conditions in
            // the template.
            'unranked' => $outsideTop && null === $standing,
        ];
    }

    /** @param list<LeaderboardEntry> $entries */
    private function appearsIn(array $entries, User $user): bool
    {
        return array_any($entries, static fn (LeaderboardEntry $entry): bool => $entry->userId === $user->id);
    }
}
