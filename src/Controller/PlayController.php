<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\GameRules;
use App\Dto\RoundOutcome;
use App\Entity\GameSession;
use App\Entity\Round;
use App\Entity\User;
use App\Exception\NotEnoughGamesException;
use App\Exception\RoundAlreadyClosedException;
use App\Security\Voter\GameSessionVoter;
use App\Service\CoverStorage;
use App\Service\GameSessionManager;
use App\Service\RevealCalculator;
use App\Service\ScoreCalculator;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The gameplay itself.
 *
 * Two rules hold across every action here: the game title never reaches a
 * template, only the JSON of a closed round; and nothing the browser sends is
 * trusted, the server clock being the only input.
 *
 * statusCode: 403 everywhere is deliberate. Left to its default, a denied
 * visitor is redirected to the login form — but they are not missing a login,
 * they are simply not the owner.
 */
#[Route('/play', name: 'app_play_')]
final class PlayController extends AbstractController
{
    public function __construct(
        private readonly GameSessionManager $gameSessionManager,
        private readonly RevealCalculator $revealCalculator,
        private readonly ScoreCalculator $scoreCalculator,
        private readonly GameRules $rules,
    ) {
    }

    /** POST because it writes, and Turbo prefetches links on hover. */
    #[Route('', name: 'start', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function start(Request $request, #[CurrentUser] ?User $user): Response
    {
        // Stateless CSRF never touches the session, so a guest may not have one
        // yet — and without an id there is no owner for the voter to check.
        $httpSession = $request->getSession();

        if (!$httpSession->isStarted()) {
            $httpSession->start();
        }

        try {
            $gameSession = $this->gameSessionManager->start($user, $httpSession->getId());
        } catch (NotEnoughGamesException $exception) {
            $this->addFlash('error', \sprintf(
                'Le catalogue ne contient que %d jeu(x) jouable(s), il en faut %d. Lance « symfony console app:import-games ».',
                $exception->available,
                $exception->required,
            ));

            return $this->redirectToRoute('app_home');
        }

        return $this->redirectToRoute('app_play_round', ['session' => $gameSession->id, 'number' => 1]);
    }

    /**
     * array|Response because the listener behind #[Template] steps aside as soon
     * as an action hands back a Response.
     *
     * @return array<string, mixed>|Response
     */
    #[Route('/{session}/round/{number}', name: 'round', requirements: ['number' => '\d+'], methods: ['GET'])]
    #[Template('play/round.html.twig')]
    #[IsGranted(GameSessionVoter::PLAY, subject: 'session', statusCode: Response::HTTP_FORBIDDEN)]
    public function round(GameSession $session, int $number): array|Response
    {
        // A tab closed mid-round leaves the clock running server side.
        $this->gameSessionManager->closeExpiredRounds($session);

        $current = $session->currentRound;

        if (null === $current) {
            return $this->redirectToRoute('app_play_result', ['session' => $session->id]);
        }

        // Only the round in progress is reachable: going back would give a second
        // look at a cover, jumping ahead would start every round at once.
        if ($current->number !== $number) {
            return $this->redirectToRoute('app_play_round', ['session' => $session->id, 'number' => $current->number]);
        }

        $this->gameSessionManager->startRound($current);

        $revealedTiles = $this->gameSessionManager->revealedTiles($current);

        return [
            // No Game in the template scope: the title cannot leak by accident.
            'session_id' => $session->id,
            'round_number' => $current->number,
            'rounds_total' => $this->rules->roundsPerSession,
            'session_score' => $session->currentScore,
            'progress' => $this->progressOf($session),
            'tiles' => $this->rules->roundTiles,
            'interval' => $this->revealCalculator->interval(),
            'duration' => $this->rules->roundDuration,
            'revealed_tiles' => $revealedTiles,
            // What the round is worth right now. The browser recomputes it on
            // every tile from the two values below.
            'potential_score' => $this->scoreCalculator->scoreFor($revealedTiles),
            'base_score' => $this->rules->baseScore,
            'penalty_per_tile' => $this->scoreCalculator->penaltyPerTile(),
            'remaining_seconds' => $this->gameSessionManager->remainingSeconds($current),
            'reveal_order' => $this->revealCalculator->revealOrder($current->revealSeed()),
        ];
    }

    /**
     * Neutral URL for the cover: the file is named after the slug, so serving it
     * directly would put the answer in the network tab.
     */
    #[Route('/{session}/round/{number}/image', name: 'image', requirements: ['number' => '\d+'], methods: ['GET'])]
    #[Cache(maxage: 3600)]
    #[IsGranted(GameSessionVoter::PLAY, subject: 'session', statusCode: Response::HTTP_FORBIDDEN)]
    public function image(GameSession $session, int $number, CoverStorage $coverStorage): BinaryFileResponse
    {
        $round = $this->roundOf($session, $number);
        $filename = $round->game->localImage;

        if (null === $filename || !$coverStorage->exists($filename)) {
            throw $this->createNotFoundException('This round has no cover.');
        }

        // public: false here and not on the attribute: a BinaryFileResponse marks
        // itself public in its constructor, and #[Cache] never overrides a
        // directive the response already carries.
        $response = new BinaryFileResponse($coverStorage->path($filename), public: false);
        // A neutral download name: left to the constructor it would be the file on
        // disk, which is the answer.
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, 'cover.jpg');

        return $response;
    }

    #[Route('/{session}/round/{number}/answer', name: 'answer', requirements: ['number' => '\d+'], methods: ['POST'])]
    #[IsGranted(GameSessionVoter::PLAY, subject: 'session', statusCode: Response::HTTP_FORBIDDEN)]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function answer(Request $request, GameSession $session, int $number): JsonResponse
    {
        $round = $this->roundOf($session, $number);
        $answer = trim((string) $request->getPayload()->get('answer', ''));

        try {
            $outcome = $this->gameSessionManager->submitAnswer($round, $answer);
        } catch (RoundAlreadyClosedException $exception) {
            return $this->closedRoundResponse($exception);
        }

        return $this->outcomeResponse($session, $number, $outcome);
    }

    /**
     * "I don't know", and the timeout the browser reports — one endpoint, because
     * the elapsed time decides between Skipped and Failed, not the client.
     */
    #[Route('/{session}/round/{number}/skip', name: 'skip', requirements: ['number' => '\d+'], methods: ['POST'])]
    #[IsGranted(GameSessionVoter::PLAY, subject: 'session', statusCode: Response::HTTP_FORBIDDEN)]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function skip(GameSession $session, int $number): JsonResponse
    {
        $round = $this->roundOf($session, $number);

        try {
            $outcome = $this->gameSessionManager->skip($round);
        } catch (RoundAlreadyClosedException $exception) {
            return $this->closedRoundResponse($exception);
        }

        return $this->outcomeResponse($session, $number, $outcome);
    }

    /**
     * The only screen that walks the whole graph. MapEntity swaps the default
     * lookup for the repository's join query, turning a dozen SELECTs into two.
     *
     * @return array<string, mixed>|Response
     */
    #[Route('/{session}/result', name: 'result', methods: ['GET'])]
    #[Template('play/result.html.twig')]
    #[IsGranted(GameSessionVoter::PLAY, subject: 'session', statusCode: Response::HTTP_FORBIDDEN)]
    public function result(
        #[MapEntity(expr: 'repository.findWithRounds(session)')] GameSession $session,
    ): array|Response {
        $this->gameSessionManager->closeExpiredRounds($session);

        $current = $session->currentRound;

        if (null !== $current) {
            return $this->redirectToRoute('app_play_round', ['session' => $session->id, 'number' => $current->number]);
        }

        // The session is over: the titles may now be displayed.
        return [
            'session' => $session,
            'rounds_total' => $this->rules->roundsPerSession,
        ];
    }

    /** From the loaded collection, and a 404 otherwise: the URL is user supplied. */
    private function roundOf(GameSession $session, int $number): Round
    {
        return $session->round($number) ?? throw $this->createNotFoundException('Unknown round.');
    }

    private function outcomeResponse(GameSession $session, int $number, RoundOutcome $outcome): JsonResponse
    {
        $nextUrl = $outcome->sessionOver
            ? $this->generateUrl('app_play_result', ['session' => $session->id])
            : $this->generateUrl('app_play_round', ['session' => $session->id, 'number' => $number + 1]);

        return $this->json($outcome->toPayload($session->currentScore, $nextUrl));
    }

    private function closedRoundResponse(RoundAlreadyClosedException $exception): JsonResponse
    {
        // 409 and not 403: the request is legitimate, the state is not.
        return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
    }

    /**
     * Round statuses for the progress bar, without exposing the games.
     *
     * @return list<array{number: int, status: string, label: string, current: bool}>
     */
    private function progressOf(GameSession $session): array
    {
        $current = $session->currentRound;

        return array_map(
            static fn (Round $round): array => [
                'number' => $round->number,
                'status' => $round->status->value,
                'label' => $round->status->label(),
                'current' => $round === $current,
            ],
            $session->rounds->toArray(),
        );
    }
}
