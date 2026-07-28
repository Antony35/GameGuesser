<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Game;
use App\Form\GameFormType;
use App\Repository\GameRepository;
use App\Repository\GenreRepository;
use App\Repository\PlatformRepository;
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
 * No #[IsGranted] anywhere in this class: the ^/admin rule of security.yaml
 * covers the whole section. It is the one place in the project where a URL
 * prefix says it better than an attribute per route — including for the routes
 * batch 7 has yet to write.
 *
 * The rule the whole class turns around: a game referenced by a round carries
 * the history of finished sessions, so it cannot be deleted. Retiring it means
 * taking its cover away, which makes Game::$playable false and drops it out of
 * the draw without touching a single score.
 */
#[Route('/admin/games', name: 'app_admin_game_')]
final class AdminGameController extends AbstractController
{
    /** Cards per page. A display choice, like the TOP of the leaderboard. */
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
        GenreRepository $genreRepository,
        PlatformRepository $platformRepository,
        // Query parameters rather than a FormType in GET: there is nothing to
        // validate beyond "an integer", nothing to persist, and MapQueryParameter
        // already turns ?page=0 or ?genre=abc into a 404 before the action runs.
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 1])]
        int $page = 1,
        // FILTER_NULL_ON_FAILURE, and it is not cosmetic: the "Tous" option of
        // the select posts an empty value, so every filtered request carries
        // ?genre=. Without the flag, filter_var fails on that empty string and
        // MapQueryParameter answers 404 — the whole filter form was unusable as
        // soon as a title was typed. With it, anything that is not an integer
        // simply drops the filter.
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, flags: \FILTER_NULL_ON_FAILURE)]
        ?int $genre = null,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, flags: \FILTER_NULL_ON_FAILURE)]
        ?int $platform = null,
        #[MapQueryParameter]
        ?string $q = null,
    ): array {
        // An id pointing at nothing simply drops the filter: a stale bookmark
        // shows the whole catalogue instead of a 404.
        $selectedGenre = null !== $genre ? $genreRepository->find($genre) : null;
        $selectedPlatform = null !== $platform ? $platformRepository->find($platform) : null;

        $paginator = $this->games->paginateForAdmin($selectedGenre, $selectedPlatform, $q, $page, self::PER_PAGE);
        $games = iterator_to_array($paginator);

        return [
            'games' => $games,
            // Counted once for the page, not once per card: the card only needs
            // to know whether the delete button belongs there.
            'round_counts' => $this->games->roundCountsFor(array_map(
                static fn (Game $game): int => (int) $game->id,
                $games,
            )),
            'genres' => $genreRepository->findBy([], ['name' => 'ASC']),
            'platforms' => $platformRepository->findBy([], ['name' => 'ASC']),
            'selected_genre' => $selectedGenre,
            'selected_platform' => $selectedPlatform,
            'search' => $q,
            'page' => $page,
            'pages' => max(1, (int) ceil(\count($paginator) / self::PER_PAGE)),
            'total' => \count($paginator),
        ];
    }

    /** @return array<string, mixed>|Response */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    #[Template('admin/game/form.html.twig')]
    public function new(Request $request): array|Response
    {
        // No entity handed over: the Form component builds it through the
        // empty_data callback of GameFormType, which is what derives the slug.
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
            // No persist: the entity is already managed, flush writes what
            // changed on it.
            $this->entityManager->flush();

            $this->addFlash('success', \sprintf('« %s » a été mis à jour.', $game->title));

            return $this->redirectToRoute('app_admin_game_index');
        }

        return ['form' => $form, 'game' => $game];
    }

    /**
     * Deletes a game nobody has played yet.
     *
     * The check is repeated here even though the card hides the button: the
     * template decides what is shown, this action decides what happens. A
     * hand-made POST must not be able to take rounds down with it.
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

        // The file goes first: once the row is gone, nothing remembers its name.
        $this->covers->detach($game);
        // The join tables follow on their own — Game owns both ManyToMany sides.
        $this->entityManager->remove($game);
        $this->entityManager->flush();

        $this->addFlash('success', \sprintf('« %s » a été supprimé.', $game->title));

        return $this->redirectToRoute('app_admin_game_index');
    }

    /**
     * Retires a game without deleting it.
     *
     * The way out for a game already played: no cover, no draw, history intact.
     */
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
     * Serves a cover to the admin panel.
     *
     * app_play_image cannot be reused: it is indexed on a round and guarded by
     * GameSessionVoter. Here the firewall has already established who is asking,
     * and an admin is allowed to see the answer — this is the one screen where
     * the cover is meant to be recognisable.
     *
     * No #[Cache]: a cover just replaced has to show up straight away, so the
     * response stays revalidated. public: false all the same, so no shared cache
     * keeps a copy.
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
     * Moves the uploaded file to var/covers/, when one was sent.
     *
     * An empty field on the edit form means "leave the cover alone", not "remove
     * it": removing goes through its own action, which the admin has to click.
     */
    private function applyCover(Game $game, FormInterface $form): void
    {
        $upload = $form->get('cover')->getData();

        if ($upload instanceof UploadedFile) {
            $this->covers->replace($game, $upload);
        }
    }
}
