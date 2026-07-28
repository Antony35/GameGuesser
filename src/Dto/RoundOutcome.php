<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Round;
use App\Enum\RoundStatus;

/**
 * What the server answers to a submission, before it becomes JSON.
 *
 * The constructor is private: the title can only be filled by closed(), so a
 * wrong answer physically cannot leak it.
 */
final readonly class RoundOutcome
{
    private function __construct(
        public bool $correct,
        public RoundStatus $status,
        public int $score,
        public ?string $title,
        public bool $sessionOver,
    ) {
    }

    /** Round still open: the player may try again until the timer runs out. */
    public static function wrongAnswer(): self
    {
        return new self(false, RoundStatus::InProgress, 0, null, false);
    }

    /** Round closed, whatever the reason: this is where the title is released. */
    public static function closed(Round $round, bool $sessionOver): self
    {
        return new self(
            RoundStatus::Found === $round->status,
            $round->status,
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
     *
     * @return array{
     *     correct: bool,
     *     statusLabel: string,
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
            'statusLabel' => $this->status->label(),
            'score' => $this->score,
            'roundOver' => $this->status->isOver(),
            'sessionOver' => $this->sessionOver,
            'title' => $this->title,
            'sessionScore' => $sessionScore,
            'nextUrl' => $nextUrl,
        ];
    }
}
