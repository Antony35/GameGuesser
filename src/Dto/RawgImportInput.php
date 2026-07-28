<?php

declare(strict_types=1);

namespace App\Dto;

use App\Service\Rawg\RawgClient;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What an import asks for, whoever is asking.
 *
 * The console command and the admin form build the same object and hand it to
 * the same service, so no import rule exists twice. Where they legitimately
 * differ is the ceiling, and that is a validation group rather than a class.
 *
 * The filters are slugs and not ids: `nintendo-switch` survives being typed on a
 * console, `7` does not.
 */
final class RawgImportInput
{
    public const int DEFAULT_LIMIT = 20;

    /**
     * One RAWG page. Beyond that, a synchronous request would be doing dozens of
     * sequential cover downloads under max_execution_time.
     */
    public const int WEB_MAX_LIMIT = RawgClient::MAX_PAGE_SIZE;

    #[Assert\Positive(message: 'Il faut demander au moins un jeu.')]
    #[Assert\LessThanOrEqual(
        value: self::WEB_MAX_LIMIT,
        // The console validates the Default group alone, so it may ask for more.
        groups: ['web'],
        message: 'Depuis le panel, {{ compared_value }} jeux au maximum par import. Utilise la commande console au-delà.',
    )]
    public int $limit = self::DEFAULT_LIMIT;

    /** RAWG genre slug, e.g. `action`. Null imports every genre. */
    public ?string $genre = null;

    /** RAWG platform slug, e.g. `nintendo-switch`. Null imports every platform. */
    public ?string $platform = null;
}
