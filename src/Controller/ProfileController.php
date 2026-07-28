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
 * #[IsGranted] is kept even though the non-nullable #[CurrentUser] below already
 * denies anonymous access: relying on that alone would make the protection a
 * side effect of an argument type, one `?` away from vanishing unnoticed.
 *
 * No statusCode, unlike the game routes: a visitor landing here really is
 * missing a login, and being sent to the form is what they want.
 */
final class ProfileController extends AbstractController
{
    /** A display preference, not a rule of the game. */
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
        // Validated before the action runs, so the offset computed downstream can
        // never go negative.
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
        ];
    }
}
