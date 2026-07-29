<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Game;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Keeps a game and its cover file in step, for an upload.
 *
 * The counterpart of CoverDownloader — same destination, a file an admin picked
 * instead of a URL. It assigns Game::$localImage itself: left to the three
 * actions that call it, "delete the old file then set the new name" would be
 * forgotten in one of them and leave an orphan in var/covers/.
 *
 * Files are named after the slug, which never changes, so renaming a game leaves
 * its cover alone.
 */
final readonly class GameCoverManager
{
    private const string FALLBACK_EXTENSION = 'jpg';

    public function __construct(
        private CoverStorage $storage,
    ) {
    }

    public function replace(Game $game, UploadedFile $file): void
    {
        // guessExtension() reads the real MIME type, not the name the browser
        // sent: an upload called cover.jpg holding a PNG is stored as .png.
        $filename = $game->slug.'.'.($file->guessExtension() ?? self::FALLBACK_EXTENSION);

        // First, because a changed extension would otherwise leave slug.jpg next
        // to the new slug.png, unreachable and never cleaned up.
        $this->detach($game);

        $this->storage->write($filename, $file->getContent());
        $game->localImage = $filename;
    }

    /**
     * Removes the cover, which turns Game::$playable false and takes the game out
     * of the draw — the way to retire one that has been played and so cannot be
     * deleted.
     */
    public function detach(Game $game): void
    {
        if (null === $game->localImage) {
            return;
        }

        $this->storage->remove($game->localImage);
        $game->localImage = null;
    }
}
