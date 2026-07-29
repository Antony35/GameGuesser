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
 * Owns no import rule: it builds a RawgImportInput, hands it to
 * GameImportService and prints the ImportResult, exactly as /admin/import does.
 * Rerunning it is safe — a known game is completed, never duplicated.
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
        #[Option(description: 'How many games to add to the catalogue')]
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

        // Started on the first import and not before the call: the service
        // resolves the filters first, and a run dying on an unknown genre would
        // leave a bar sitting above the error. A run that finds fewer new games
        // than asked never reaches the end — progressFinish() fills what is left.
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

        if ($result->created < $input->limit) {
            $io->warning(\sprintf(
                '%d jeu(x) ajouté(s) sur les %d demandés : sur %d résultats parcourus, RAWG n’a rien proposé d’autre que le catalogue ne connaisse déjà.',
                $result->created,
                $input->limit,
                $result->examined,
            ));

            return Command::SUCCESS;
        }

        $io->success(\sprintf('%d jeu(x) ajouté(s) au catalogue.', $result->created));

        return Command::SUCCESS;
    }
}
