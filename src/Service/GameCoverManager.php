<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Game;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Keeps a game and its cover file in step.
 *
 * The counterpart of CoverDownloader: same destination, different source — one
 * starts from a RAWG or Steam URL, the other from a file an admin picked. Both
 * write through CoverStorage, which is the only class that knows where covers
 * live.
 *
 * This one does assign Game::$localImage, unlike the downloader whose caller
 * does it: leaving that to the controller would mean writing "delete the old
 * file, then set the new name" in three actions, and forgetting it in one would
 * leave an orphan file in var/covers/ nothing points at any more.
 *
 * The file is named after the slug, which never changes once a game is created.
 * A renamed title therefore leaves the file alone.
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
        // guessExtension() reads the actual MIME type, not the name the browser
        // sent: an upload called cover.jpg holding a PNG is stored as .png.
        $filename = $game->slug.'.'.($file->guessExtension() ?? self::FALLBACK_EXTENSION);

        // Dropping the previous file first matters when the extension changes:
        // slug.jpg would otherwise survive next to the new slug.png, unreachable
        // and never cleaned up.
        $this->detach($game);

        $this->storage->write($filename, $file->getContent());
        $game->localImage = $filename;
    }

    /**
     * Removes the cover, which takes the game out of the draw.
     *
     * Game::$playable turns false, so pickRandom() ignores it — the way to
     * retire a game that has already been played and therefore cannot be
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
