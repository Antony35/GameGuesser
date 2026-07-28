<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\GameRules;
use App\Entity\User;
use App\Repository\GameSessionRepository;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A player's own history.
 *
 * The access check is stated once, here, and not again in the access_control of
 * security.yaml: the attribute travels with the route, a YAML path does not.
 *
 * IsGranted is kept even though the non-nullable #[CurrentUser] below already
 * denies anonymous access on its own — UserValueResolver throws when it has no
 * user to hand over. Relying on that alone would make the protection a side
 * effect of an argument type, one `?` away from vanishing unnoticed.
 *
 * Here the default 401 is the right answer, unlike the game routes: a visitor
 * landing on /profile really is missing a login, and being sent to the form is
 * what they want. This is why no statusCode is passed.
 */
final class ProfileController extends AbstractController
{
    /**
     * Sessions per page. A display preference, not a rule of the game: GameRules
     * stays the five numbers of the spec.
     */
    private const int PER_PAGE = 10;

    public function __construct(
        private readonly GameSessionRepository $sessions,
        private readonly GameRules $rules,
    ) {
    }

    /** @return array<string, mixed> */
    #[Route('/profile', name: 'app_profile', methods: ['GET'])]
    #[Template('profile/index.html.twig')]
    #[IsGranted(User::ROLE_USER)]
    public function __invoke(
        #[CurrentUser] User $user,
        // MapQueryParameter validates before the action runs: ?page=0 or ?page=x
        // is a 404, so the offset computed in the repository can never go negative.
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 1])]
        int $page = 1,
    ): array {
        $paginator = $this->sessions->paginateForUser($user, $page, self::PER_PAGE);

        return [
            'sessions' => $paginator,
            'page' => $page,
            'total' => \count($paginator),
            'per_page' => self::PER_PAGE,
            'rounds_total' => $this->rules->roundsPerSession,
            // No max_score any more: the ScoreBadge component computes it from
            // ScoreCalculator, so three controllers no longer have to remember
            // to pass the same number.
        ];
    }
}
