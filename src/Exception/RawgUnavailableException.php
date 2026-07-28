<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when RAWG could not be reached, or answered something unusable.
 *
 * One exception for a network failure, an invalid key and an exhausted quota:
 * from where the caller stands no data came back, and the difference only shows
 * in the sentence the admin reads — hence the named constructors, and hence
 * French.
 */
final class RawgUnavailableException extends \RuntimeException
{
    public static function transport(\Throwable $previous): self
    {
        return new self("L'API RAWG est injoignable. Réessaie dans un moment.", previous: $previous);
    }

    public static function invalidKey(): self
    {
        return new self('RAWG a refusé la clé API (401). Vérifie RAWG_API_KEY dans .env.local.');
    }

    public static function quotaExceeded(): self
    {
        return new self('Quota RAWG dépassé (429). Le plan gratuit est limité, réessaie plus tard.');
    }

    public static function unexpectedStatus(int $status): self
    {
        return new self(\sprintf('RAWG a répondu %d, ce qui n\'était pas prévu.', $status));
    }

    public static function malformedPayload(): self
    {
        return new self("RAWG a renvoyé une réponse illisible : le format de l'API a peut-être changé.");
    }
}
