<?php

declare(strict_types=1);

namespace App\Command;

use App\Dto\RawgImportInput;
use App\Exception\RawgUnavailableException;
use App\Exception\UnknownRawgFilterException;
use App\Repository\GameRepository;
use App\Service\Rawg\GameImportService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fills the catalogue from RAWG.
 *
 * The command owns no import rule whatsoever: it builds a RawgImportInput,
 * hands it to GameImportService and prints the ImportResult. /admin/import does
 * exactly the same three things through a form. Everything that could differ
 * between the two — pagination, deduplication, cover download — lives in the
 * service, where a single test covers both.
 *
 * Rerunning it is safe by construction: a game already in the catalogue is
 * recognised and completed, never duplicated nor overwritten.
 */
#[AsCommand(
    name: 'app:import-games',
    description: 'Import games from the RAWG API into the catalogue',
)]
final class ImportGamesCommand
{
    public function __construct(
        private readonly GameImportService $importer,
        private readonly GameRepository $games,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'How many RAWG results to examine')]
        int $limit = RawgImportInput::DEFAULT_LIMIT,
        #[Option(description: 'RAWG genre slug, e.g. action or role-playing-games-rpg')]
        ?string $genre = null,
        #[Option(description: 'RAWG platform slug, e.g. pc or nintendo-switch')]
        ?string $platform = null,
    ): int {
        $input = new RawgImportInput();
        $input->limit = $limit;
        $input->genre = $genre;
        $input->platform = $platform;

        if ($input->limit < 1) {
            $io->error('Il faut demander au moins un jeu.');

            return Command::INVALID;
        }

        $io->title('Import RAWG');

        // The bar starts on the first game rather than before the call: the
        // service resolves the filters first, and a run that dies on an unknown
        // genre would otherwise leave a bar sitting at 100% above the error.
        // Sized on the ceiling, since the real total is unknown until the last
        // page comes back — progressFinish() fills whatever is left.
        $started = false;
        $onProgress = function () use ($io, $input, &$started): void {
            if (!$started) {
                $io->progressStart($input->limit);
                $started = true;
            }

            $io->progressAdvance();
        };

        try {
            $result = $this->importer->import($input, $onProgress);
        } catch (UnknownRawgFilterException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        } catch (RawgUnavailableException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if ($started) {
            $io->progressFinish();
        }

        $io->definitionList(
            ['Importés' => $result->created],
            ['Déjà connus' => $result->duplicates],
            ['Écartés (sans jaquette ou invalides)' => $result->rejected],
            ['Jouables au total' => $this->games->statistics()->playable],
        );

        if ([] !== $result->errors) {
            $io->warning(\sprintf("%d refus détaillés :\n- %s", \count($result->errors), implode("\n- ", $result->errors)));
        }

        if (0 === $result->examined) {
            $io->warning('RAWG n’a renvoyé aucun résultat pour ces filtres.');

            return Command::SUCCESS;
        }

        $io->success(\sprintf('%d jeu(x) ajouté(s) au catalogue.', $result->created));

        return Command::SUCCESS;
    }
}
