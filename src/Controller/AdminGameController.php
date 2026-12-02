<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Game;
use App\Entity\Genre;
use App\Entity\Platform;
use App\Form\GameFormType;
use App\Repository\GameRepository;
use App\Service\CoverStorage;
use App\Service\GameCoverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * The catalogue, as an admin sees it.
 *
 * No #[IsGranted] in this class: the ^/admin rule of security.yaml covers the
 * whole section, the one place where a URL prefix says it better than an
 * attribute per route.
 *
 * The rule the class turns around: a game referenced by a round carries the
 * history of finished sessions and cannot be deleted. Retiring it means taking
 * its cover away, which drops it out of the draw without touching a score.
 */
#[Route('/admin/games', name: 'app_admin_game_')]
final class AdminGameController extends AbstractController
{
    /** A display choice, like the TOP of the leaderboard. */
    private const int PER_PAGE = 12;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly GameRepository $games,
        private readonly GameCoverManager $covers,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[Route('', name: 'index', methods: ['GET'])]
    #[Template('admin/game/index.html.twig')]
    public function index(
        // Query parameters and not a FormType: nothing to validate beyond "an
        // integer", nothing to persist.
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 1])]
        int $page = 1,
        // FILTER_NULL_ON_FAILURE is not cosmetic: the "Tous" option posts an
        // empty value, so every filtered request carries ?genre=. Without the
        // flag filter_var fails on it and the action answers 404 — which made the
        // whole filter form unusable as soon as a title was typed.
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, flags: \FILTER_NULL_ON_FAILURE)]
        ?int $genre = null,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, flags: \FILTER_NULL_ON_FAILURE)]
        ?int $platform = null,
        #[MapQueryParameter]
        ?string $q = null,
    ): array {
        $genres = $this->entityManager->getRepository(Genre::class);
        $platforms = $this->entityManager->getRepository(Platform::class);

        // An id pointing at nothing drops the filter: a stale bookmark shows the
        // whole catalogue rather than a 404.
        $selectedGenre = null !== $genre ? $genres->find($genre) : null;
        $selectedPlatform = null !== $platform ? $platforms->find($platform) : null;

        $paginator = $this->games->paginateForAdmin($selectedGenre, $selectedPlatform, $q, $page, self::PER_PAGE);
        $games = iterator_to_array($paginator);

        return [
            'games' => $games,
            // Once for the page, not once per card.
            'round_counts' => $this->games->roundCountsFor(array_map(
                static fn (Game $game): int => (int) $game->id,
                $games,
            )),
            'genres' => $genres->findBy([], ['name' => \SortDirection::Ascending]),
            'platforms' => $platforms->findBy([], ['name' => \SortDirection::Ascending]),
            'selected_genre' => $selectedGenre,
            'selected_platform' => $selectedPlatform,
            'search' => $q,
            'page' => $page,
            'total' => \count($paginator),
            'per_page' => self::PER_PAGE,
        ];
    }

    /** @return array<string, mixed>|Response */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    #[Template('admin/game/form.html.twig')]
    public function new(Request $request): array|Response
    {
        // No entity handed over: GameFormType builds it through empty_data, which
        // is what derives the slug.
        $form = $this->createForm(GameFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var Game $game */
            $game = $form->getData();
            $this->applyCover($game, $form);

            $this->entityManager->persist($game);
            $this->entityManager->flush();

            $this->addFlash('success', \sprintf('« %s » a été ajouté au catalogue.', $game->title));

            return $this->redirectToRoute('app_admin_game_index');
        }

        return ['form' => $form, 'game' => null];
    }

    /** @return array<string, mixed>|Response */
    #[Route('/{id}/edit', name: 'edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[Template('admin/game/form.html.twig')]
    public function edit(Request $request, Game $game): array|Response
    {
        $form = $this->createForm(GameFormType::class, $game);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->applyCover($game, $form);
            // No persist: the entity is already managed.
            $this->entityManager->flush();

            $this->addFlash('success', \sprintf('« %s » a été mis à jour.', $game->title));

            return $this->redirectToRoute('app_admin_game_index');
        }

        return ['form' => $form, 'game' => $game];
    }

    /**
     * The check is repeated here even though the card hides the button: the
     * template decides what is shown, the action what happens. A hand-made POST
     * must not take rounds down with it.
     */
    #[Route('/{id}/delete', name: 'delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function delete(Game $game): Response
    {
        $playedRounds = $this->games->roundCountsFor([(int) $game->id])[(int) $game->id];

        if ($playedRounds > 0) {
            $this->addFlash('error', \sprintf(
                '« %s » a déjà été joué %d fois : le supprimer effacerait ces manches. Retire sa jaquette pour le sortir du tirage.',
                $game->title,
                $playedRounds,
            ));

            return $this->redirectToRoute('app_admin_game_index');
        }

        // The file first: once the row is gone, nothing remembers its name. The
        // join tables follow on their own, Game owning both ManyToMany sides.
        $this->covers->detach($game);
        $this->entityManager->remove($game);
        $this->entityManager->flush();

        $this->addFlash('success', \sprintf('« %s » a été supprimé.', $game->title));

        return $this->redirectToRoute('app_admin_game_index');
    }

    /** The way out for a game already played: no cover, no draw, history intact. */
    #[Route('/{id}/cover/remove', name: 'remove_cover', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function removeCover(Game $game): Response
    {
        $this->covers->detach($game);
        $this->entityManager->flush();

        $this->addFlash('success', \sprintf('La jaquette de « %s » a été retirée : il ne sera plus tiré au sort.', $game->title));

        return $this->redirectToRoute('app_admin_game_index');
    }

    /**
     * app_play_image cannot be reused: it is indexed on a round and guarded by the
     * voter. Here the firewall already said who is asking, and this is the one
     * screen where a cover is meant to be recognisable.
     *
     * No #[Cache]: a cover just replaced has to show up straight away.
     */
    #[Route('/{id}/cover', name: 'cover', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function cover(Game $game, CoverStorage $storage): BinaryFileResponse
    {
        $filename = $game->localImage;

        if (null === $filename || !$storage->exists($filename)) {
            throw $this->createNotFoundException('This game has no cover.');
        }

        return new BinaryFileResponse($storage->path($filename), public: false);
    }

    /**
     * An empty field means "leave the cover alone", not "remove it": removing has
     * its own action, which the admin has to click.
     */
    private function applyCover(Game $game, FormInterface $form): void
    {
        $upload = $form->get('cover')->getData();

        if ($upload instanceof UploadedFile) {
            $this->covers->replace($game, $upload);
        }
    }
}
