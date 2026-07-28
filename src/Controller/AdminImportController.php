<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ImportResult;
use App\Dto\RawgImportInput;
use App\Exception\RawgUnavailableException;
use App\Exception\UnknownRawgFilterException;
use App\Form\RawgImportType;
use App\Service\Rawg\GameImportService;
use App\Service\Rawg\RawgClient;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Importing games from RAWG, from a browser.
 *
 * The route the ^/admin rule of security.yaml was written for back in batch 6,
 * before it existed — which is why there is no #[IsGranted] here either.
 *
 * The action is thin on purpose: build a RawgImportInput, hand it to
 * GameImportService, report the ImportResult. app:import-games does the same
 * three things. Neither of them knows how a game is deduplicated.
 *
 * Invokable: this controller has one action, and the CRUD next door already owns
 * everything else about a game.
 */
#[Route('/admin/import', name: 'app_admin_import', methods: ['GET', 'POST'])]
final class AdminImportController extends AbstractController
{
    /** Detailed rejections shown as flashes before the list is cut short. */
    private const int MAX_REPORTED_ERRORS = 5;

    public function __construct(
        private readonly RawgClient $client,
        private readonly GameImportService $importer,
    ) {
    }

    /** @return array<string, mixed>|Response */
    #[Template('admin/import.html.twig')]
    public function __invoke(Request $request): array|Response
    {
        // Fetched here rather than inside the FormType, and behind a catch: RAWG
        // being down must render a page that says so, not a 500. The lists are
        // served from the cache almost every time, so this is not a request per
        // page view.
        try {
            $genres = $this->client->genres();
            $platforms = $this->client->platforms();
            $available = true;
        } catch (RawgUnavailableException $exception) {
            $genres = $platforms = [];
            $available = false;
            $this->addFlash('error', $exception->getMessage());
        }

        $form = $this->createForm(RawgImportType::class, new RawgImportInput(), [
            'genres' => $genres,
            'platforms' => $platforms,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var RawgImportInput $input */
            $input = $form->getData();

            try {
                $this->report($this->importer->import($input));

                return $this->redirectToRoute('app_admin_game_index');
            } catch (RawgUnavailableException|UnknownRawgFilterException $exception) {
                // Back to the form with the message: the admin can retry or pick
                // another filter without retyping anything.
                $this->addFlash('error', $exception->getMessage());
            }
        }

        return [
            'form' => $form,
            'rawg_available' => $available,
            'max_limit' => RawgImportInput::WEB_MAX_LIMIT,
        ];
    }

    /**
     * Turns the tally into what the admin reads on the next page.
     *
     * Rejections are worth showing but not worth flooding: past a handful they
     * say the same thing, and the counts already carry the volume.
     */
    private function report(ImportResult $result): void
    {
        if (0 === $result->examined) {
            $this->addFlash('error', 'RAWG n’a renvoyé aucun résultat pour ces filtres.');

            return;
        }

        $this->addFlash('success', \sprintf(
            '%d jeu(x) importé(s), %d déjà connu(s), %d écarté(s) faute de jaquette exploitable.',
            $result->created,
            $result->duplicates,
            $result->rejected,
        ));

        foreach (\array_slice($result->errors, 0, self::MAX_REPORTED_ERRORS) as $error) {
            $this->addFlash('error', $error);
        }
    }
}
