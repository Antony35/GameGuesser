<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Game;
use App\Entity\Genre;
use App\Entity\Platform;
use App\Repository\GameRepository;
use App\Repository\GenreRepository;
use App\Repository\PlatformRepository;
use App\Service\CoverDownloader;
use App\Service\CoverStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Seeds the catalogue from data/games.php and downloads the covers.
 *
 * Idempotent: games are matched on their slug, so running it twice updates them
 * instead of creating duplicates. A game whose cover could not be downloaded keeps
 * a null localImage and is therefore skipped by GameRepository::pickRandom().
 */
#[AsCommand(
    name: 'app:seed-games',
    description: 'Import the handwritten game catalogue and download its covers',
)]
final class SeedGamesCommand
{
    private const string STEAM_COVER_URL = 'https://cdn.cloudflare.steamstatic.com/steam/apps/%d/library_600x900.jpg';

    /** @var array<string, Genre> */
    private array $genreCache = [];

    /** @var array<string, Platform> */
    private array $platformCache = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly GameRepository $gameRepository,
        private readonly GenreRepository $genreRepository,
        private readonly PlatformRepository $platformRepository,
        private readonly CoverDownloader $coverDownloader,
        private readonly CoverStorage $coverStorage,
        private readonly SluggerInterface $slugger,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Delete every game, genre and platform before seeding')]
        bool $reset = false,
        #[Option(description: 'Download covers again even when the file already exists')]
        bool $refreshCovers = false,
    ): int {
        /** @var list<array{title: string, steamAppId: int, releaseYear: int, genres: list<string>, platforms: list<string>}> $catalogue */
        $catalogue = require $this->projectDir.'/data/games.php';

        $io->title('Catalogue de jeux');

        if ($reset) {
            $this->reset($io);
        }

        $created = 0;
        $updated = 0;
        $withoutCover = [];

        $io->progressStart(\count($catalogue));

        foreach ($catalogue as $row) {
            $slug = $this->slugger->slug($row['title'])->lower()->toString();
            $game = $this->gameRepository->findOneBy(['slug' => $slug]);

            if (null === $game) {
                $game = new Game($row['title'], $slug);
                $this->entityManager->persist($game);
                ++$created;
            } else {
                $game->title = $row['title'];
                ++$updated;
            }

            $game->releaseYear = $row['releaseYear'];
            $game->imageUrl = \sprintf(self::STEAM_COVER_URL, $row['steamAppId']);

            $this->syncGenres($game, $row['genres']);
            $this->syncPlatforms($game, $row['platforms']);
            $this->ensureCover($game, $slug, $refreshCovers);

            if (!$game->isPlayable()) {
                $withoutCover[] = $row['title'];
            }

            $io->progressAdvance();
        }

        $this->entityManager->flush();
        $io->progressFinish();

        $io->definitionList(
            ['Créés' => $created],
            ['Mis à jour' => $updated],
            ['Jouables' => $this->gameRepository->countPlayable()],
        );

        if ([] !== $withoutCover) {
            $io->warning(\sprintf(
                "%d jeu(x) sans jaquette, exclus du tirage :\n- %s",
                \count($withoutCover),
                implode("\n- ", $withoutCover),
            ));
        }

        $io->success('Catalogue à jour.');

        return Command::SUCCESS;
    }

    private function ensureCover(Game $game, string $slug, bool $refresh): void
    {
        $filename = $slug.'.jpg';

        if (!$refresh && $this->coverStorage->exists($filename)) {
            $game->localImage = $filename;

            return;
        }

        $game->localImage = $this->coverDownloader->download((string) $game->imageUrl, $filename)
            ? $filename
            : null;
    }

    /** @param list<string> $names */
    private function syncGenres(Game $game, array $names): void
    {
        foreach ($names as $name) {
            $genre = $this->genreCache[$name] ??= $this->genreRepository->findOneBy(['name' => $name]) ?? new Genre($name);

            if (null === $genre->id) {
                $this->entityManager->persist($genre);
            }

            $game->addGenre($genre);
        }
    }

    /** @param list<string> $names */
    private function syncPlatforms(Game $game, array $names): void
    {
        foreach ($names as $name) {
            $platform = $this->platformCache[$name] ??= $this->platformRepository->findOneBy(['name' => $name]) ?? new Platform($name);

            if (null === $platform->id) {
                $this->entityManager->persist($platform);
            }

            $game->addPlatform($platform);
        }
    }

    private function reset(SymfonyStyle $io): void
    {
        foreach ($this->gameRepository->findAll() as $game) {
            if (null !== $game->localImage) {
                $this->coverStorage->remove($game->localImage);
            }

            $this->entityManager->remove($game);
        }

        // Flush before deleting genres and platforms: the join table rows still
        // point at them until the games are actually gone.
        $this->entityManager->flush();

        foreach ([...$this->genreRepository->findAll(), ...$this->platformRepository->findAll()] as $entity) {
            $this->entityManager->remove($entity);
        }

        $this->entityManager->flush();
        $this->genreCache = [];
        $this->platformCache = [];

        $io->note('Catalogue vidé.');
    }
}
