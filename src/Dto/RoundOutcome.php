<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Round;
use App\Enum\RoundStatus;

/**
 * What the server answers to a submission, before it becomes JSON.
 *
 * A typed object rather than an array: PHPStan knows its shape, and the title
 * can only be filled here, by the two named constructors that close a round.
 * A wrong answer physically cannot leak it.
 */
final readonly class RoundOutcome
{
    private function __construct(
        public bool $correct,
        public RoundStatus $status,
        public int $revealedTiles,
        public int $score,
        public ?string $title,
        public bool $sessionOver,
    ) {
    }

    /** Round still open: the player may try again until the timer runs out. */
    public static function wrongAnswer(int $revealedTiles): self
    {
        return new self(false, RoundStatus::InProgress, $revealedTiles, 0, null, false);
    }

    /** Round closed, whatever the reason: this is where the title is released. */
    public static function closed(Round $round, bool $sessionOver): self
    {
        return new self(
            RoundStatus::Found === $round->status,
            $round->status,
            $round->revealedTiles ?? 0,
            $round->score,
            $round->game->title,
            $sessionOver,
        );
    }

    /**
     * The whole contract with reveal_controller.js, in one readable place.
     *
     * The two arguments are what the DTO cannot know on its own: the running
     * total belongs to the session, and building a URL is the controller's job.
     * Declaring the shape lets PHPStan check the payload instead of watching an
     * array<string, mixed> being filled key by key across two classes.
     *
     * @return array{
     *     correct: bool,
     *     status: string,
     *     statusLabel: string,
     *     revealedTiles: int,
     *     score: int,
     *     roundOver: bool,
     *     sessionOver: bool,
     *     title: string|null,
     *     sessionScore: int,
     *     nextUrl: string,
     * }
     */
    public function toPayload(int $sessionScore, string $nextUrl): array
    {
        return [
            'correct' => $this->correct,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'revealedTiles' => $this->revealedTiles,
            'score' => $this->score,
            'roundOver' => $this->status->isOver(),
            'sessionOver' => $this->sessionOver,
            'title' => $this->title,
            'sessionScore' => $sessionScore,
            'nextUrl' => $nextUrl,
        ];
    }
}
