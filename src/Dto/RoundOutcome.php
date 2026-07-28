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
 *
 * It carries what the browser is told, nothing more. The tile count used to
 * travel here too: the entity already stores it, the browser counts its own,
 * and nothing ever read it back.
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
     * Declaring the shape lets PHPStan check the payload instead of watching an
     * array<string, mixed> being filled key by key across two classes.
     *
     * Every key here is read by reveal_controller.js. The raw status value and
     * the tile count used to travel too and were never displayed: the browser
     * counts its own tiles, and a status it does not branch on is a label.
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
