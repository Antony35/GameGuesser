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
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The gameplay itself.
 *
 * Not invokable, unlike HomeController: the six actions share a route prefix,
 * the same dependencies and the same access check, so splitting them into six
 * classes would only duplicate the constructor.
 *
 * Two rules hold across every action here:
 *  - the game title never reaches the template, only the JSON of a closed round;
 *  - nothing sent by the browser is trusted, the clock is the only input.
 *
 * statusCode: 403 on every access check is deliberate. Left to its default, a
 * denied guest raises an AccessDeniedException, which the firewall turns into
 * "please authenticate" — a 401 today, a redirect to the login form once batch 4
 * adds one. A visitor knocking on someone else's game is not missing a login,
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

    /**
     * POST and not GET: this writes to the database, and Turbo Drive prefetches
     * links on hover, which would fill the table with ghost sessions.
     */
    #[Route('', name: 'start', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function start(Request $request, #[CurrentUser] ?User $user): Response
    {
        // The stateless CSRF setup never touches the session, so a guest may not
        // have one yet. Without an id there is no owner, and the voter would let
        // anybody in: the session is started explicitly here.
        $httpSession = $request->getSession();

        if (!$httpSession->isStarted()) {
            $httpSession->start();
        }

        try {
            $gameSession = $this->gameSessionManager->start($user, $httpSession->getId());
        } catch (NotEnoughGamesException $exception) {
            $this->addFlash('error', \sprintf(
                'Le catalogue ne contient que %d jeu(x) jouable(s), il en faut %d. Lance « symfony console app:seed-games ».',
                $exception->available,
                $exception->required,
            ));

            return $this->redirectToRoute('app_home');
        }

        return $this->redirectToRoute('app_play_round', ['session' => $gameSession->id, 'number' => 1]);
    }

    #[Route('/{session}/round/{number}', name: 'round', requirements: ['number' => '\d+'], methods: ['GET'])]
    #[IsGranted(GameSessionVoter::PLAY, subject: 'session', statusCode: Response::HTTP_FORBIDDEN)]
    public function round(GameSession $session, int $number): Response
    {
        // A tab closed mid-round leaves the clock running server side; the rounds
        // that expired meanwhile are settled before anything is displayed.
        $this->gameSessionManager->closeExpiredRounds($session);

        $current = $session->currentRound();

        if (null === $current) {
            return $this->redirectToRoute('app_play_result', ['session' => $session->id]);
        }

        // Only the round in progress is reachable. Otherwise going back to an
        // earlier round would give a second look at its cover, and jumping ahead
        // would let a player start every round at once.
        if ($current->number !== $number) {
            return $this->redirectToRoute('app_play_round', ['session' => $session->id, 'number' => $current->number]);
        }

        $this->gameSessionManager->startRound($current);

        $revealedTiles = $this->gameSessionManager->revealedTiles($current);

        return $this->render('play/round.html.twig', [
            // Deliberately no Game object in the template scope: the title cannot
            // leak into the HTML by accident.
            'session_id' => $session->id,
            'round_number' => $current->number,
            'rounds_total' => $this->rules->roundsPerSession,
            'session_score' => $session->currentScore(),
            'progress' => $this->progressOf($session),
            'tiles' => $this->rules->roundTiles,
            'interval' => $this->revealCalculator->interval(),
            'duration' => $this->rules->roundDuration,
            'revealed_tiles' => $revealedTiles,
            // What the round is worth right now. The template only prints it; the
            // browser recomputes it on every tile from the two values below,
            // because it is the only one that knows the timer has moved.
            'potential_score' => $this->scoreCalculator->scoreFor($revealedTiles),
            'base_score' => $this->rules->baseScore,
            'penalty_per_tile' => $this->scoreCalculator->penaltyPerTile(),
            'remaining_seconds' => $this->gameSessionManager->remainingSeconds($current),
            'reveal_order' => $this->revealCalculator->revealOrder($current->revealSeed()),
        ]);
    }

    /**
     * Neutral URL for the cover.
     *
     * The file lives in var/covers/, outside public/, and its name is built from
     * the slug: serving it directly would put the answer in the network tab.
     */
    #[Route('/{session}/round/{number}/image', name: 'image', requirements: ['number' => '\d+'], methods: ['GET'])]
    #[IsGranted(GameSessionVoter::PLAY, subject: 'session', statusCode: Response::HTTP_FORBIDDEN)]
    public function image(GameSession $session, int $number, CoverStorage $coverStorage): BinaryFileResponse
    {
        $round = $this->roundOf($session, $number);
        $filename = $round->game->localImage;

        if (null === $filename || !$coverStorage->exists($filename)) {
            throw $this->createNotFoundException('This round has no cover.');
        }

        $response = new BinaryFileResponse($coverStorage->path($filename));
        // A neutral download name, otherwise the browser would expose the slug.
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, 'cover.jpg');
        $response->setPrivate();
        $response->setMaxAge(3600);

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
     * "I don't know", and the timeout the browser reports.
     *
     * Same endpoint for both: the server compares the elapsed time to the round
     * duration to decide between Skipped and Failed, so the client cannot lie.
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
     * The recap is the only screen that walks the whole graph — five rounds and
     * their five games. MapEntity replaces the default lookup by the join query
     * of the repository, which turns a dozen SELECTs into two.
     */
    #[Route('/{session}/result', name: 'result', methods: ['GET'])]
    #[IsGranted(GameSessionVoter::PLAY, subject: 'session', statusCode: Response::HTTP_FORBIDDEN)]
    public function result(
        #[MapEntity(expr: 'repository.findWithRounds(session)')] GameSession $session,
    ): Response {
        $this->gameSessionManager->closeExpiredRounds($session);

        $current = $session->currentRound();

        if (null !== $current) {
            return $this->redirectToRoute('app_play_round', ['session' => $session->id, 'number' => $current->number]);
        }

        // The session is over: the titles may now be displayed.
        return $this->render('play/result.html.twig', [
            'session' => $session,
            'rounds_total' => $this->rules->roundsPerSession,
            'max_score' => $this->scoreCalculator->maxSessionScore($this->rules->roundsPerSession),
        ]);
    }

    /**
     * Round of the session bearing this number.
     *
     * Read from the already loaded collection rather than queried again, and a
     * 404 when it does not exist: the URL is user supplied.
     */
    private function roundOf(GameSession $session, int $number): Round
    {
        return $session->round($number) ?? throw $this->createNotFoundException('Unknown round.');
    }

    private function outcomeResponse(GameSession $session, int $number, RoundOutcome $outcome): JsonResponse
    {
        $nextUrl = $outcome->sessionOver
            ? $this->generateUrl('app_play_result', ['session' => $session->id])
            : $this->generateUrl('app_play_round', ['session' => $session->id, 'number' => $number + 1]);

        return $this->json($outcome->toPayload($session->currentScore(), $nextUrl));
    }

    private function closedRoundResponse(RoundAlreadyClosedException $exception): JsonResponse
    {
        // 409 and not 403: the request is legitimate, the state is not.
        return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
    }

    /**
     * Round statuses for the progress bar, without ever exposing the games.
     *
     * @return list<array{number: int, status: string, label: string, score: int, current: bool}>
     */
    private function progressOf(GameSession $session): array
    {
        $current = $session->currentRound();
        $progress = [];

        foreach ($session->rounds as $round) {
            $progress[] = [
                'number' => $round->number,
                'status' => $round->status->value,
                'label' => $round->status->label(),
                'score' => $round->score,
                'current' => $round === $current,
            ];
        }

        return $progress;
    }
}
