<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\GameSession;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Closes the IDOR on game sessions: without it, changing {session} in the URL
 * would hand over somebody else's game.
 *
 * A session belongs either to a logged in user (batch 4) or to the HTTP session
 * of a guest. Both branches live here from the start, so authentication will not
 * require touching this class.
 *
 * @extends Voter<string, GameSession>
 */
final class GameSessionVoter extends Voter
{
    public const string PLAY = 'PLAY';

    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::PLAY === $attribute && $subject instanceof GameSession;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        // A session owned by a User is only ever reachable by that User: the two
        // branches are exclusive, so a logged in player cannot reach it through
        // the HTTP session it happened to be created under either.
        if (null !== $subject->user) {
            if ($subject->user === $token->getUser()) {
                return true;
            }

            $vote?->addReason('This game session belongs to another player.');

            return false;
        }

        if ($this->ownsAsGuest($subject)) {
            return true;
        }

        // Symfony 8 collects these reasons in the profiler, which turns a blank
        // 403 into an explanation.
        $vote?->addReason('This game session belongs to another visitor.');

        return false;
    }

    private function ownsAsGuest(GameSession $gameSession): bool
    {
        $ownerId = $gameSession->sessionId;
        $request = $this->requestStack->getCurrentRequest();

        if (null === $ownerId || null === $request || !$request->hasSession()) {
            return false;
        }

        $session = $request->getSession();

        // getId() reads the native session id, which stays empty until the
        // session is started. Resuming an existing one is free: hasPreviousSession()
        // means the browser already sent the cookie, so nothing new is created.
        if (!$session->isStarted()) {
            if (!$request->hasPreviousSession()) {
                return false;
            }

            $session->start();
        }

        return '' !== $session->getId() && hash_equals($ownerId, $session->getId());
    }
}
