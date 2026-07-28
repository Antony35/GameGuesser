<?php

declare(strict_types=1);

namespace App\Dto;

use App\Service\Rawg\RawgClient;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What an import asks for, whoever is asking.
 *
 * The console command and the admin form both build this object and hand it to
 * the same service — which is the whole point of §7 of the spec: no import logic
 * exists twice. Where they legitimately differ is the ceiling, and that
 * difference is expressed by a validation group rather than by a second class.
 *
 * The two filters are slugs, not ids: `nintendo-switch` survives being typed on
 * a console, `7` does not. GameImportService resolves them against the RAWG
 * reference lists, which is also what turns a typo into a clear error instead of
 * an import that quietly returns nothing.
 */
final class RawgImportInput
{
    public const int DEFAULT_LIMIT = 20;

    /**
     * One RAWG page. Beyond that, a synchronous HTTP request would be doing
     * dozens of sequential cover downloads under max_execution_time.
     *
     * Derived from the API's own ceiling rather than copied as a 40, the way
     * GameRules derives penaltyPerTile instead of restating it.
     */
    public const int WEB_MAX_LIMIT = RawgClient::MAX_PAGE_SIZE;

    #[Assert\Positive(message: 'Il faut demander au moins un jeu.')]
    #[Assert\LessThanOrEqual(
        value: self::WEB_MAX_LIMIT,
        // Only checked when the form asks for the `web` group. The console
        // command validates the Default group alone and is therefore free to
        // import as many games as it is told to.
        groups: ['web'],
        message: 'Depuis le panel, {{ compared_value }} jeux au maximum par import. Utilise la commande console au-delà.',
    )]
    public int $limit = self::DEFAULT_LIMIT;

    /** RAWG genre slug, e.g. `action`. Null imports every genre. */
    public ?string $genre = null;

    /** RAWG platform slug, e.g. `nintendo-switch`. Null imports every platform. */
    public ?string $platform = null;
}
