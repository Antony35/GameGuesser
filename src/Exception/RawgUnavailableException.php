<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when RAWG could not be reached, or answered something unusable.
 *
 * A single exception for a network failure, an invalid key and an exhausted
 * quota: from where the caller stands they are the same event — no data came
 * back — and the difference only matters in the sentence shown to the admin.
 * That sentence is carried by the message, in French, because it is read by a
 * human in a console recap or a flash message rather than by code.
 *
 * The named constructors are what keep that wording in one place instead of
 * spreading it across the client's switch.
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

    /** The response was not the JSON object the client expected. */
    public static function malformedPayload(): self
    {
        return new self("RAWG a renvoyé une réponse illisible : le format de l'API a peut-être changé.");
    }
}
