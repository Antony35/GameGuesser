<?php

declare(strict_types=1);

namespace App\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Previous / next links over a paginated list.
 *
 * A class and not an anonymous component because of $pages: how many pages a
 * total makes is a rule, and it lived copied in ProfileController and
 * AdminGameController. Neither computes it any more.
 */
#[AsTwigComponent]
final class Pagination
{
    public int $page = 1;

    /** Rows in the whole list, not on the page. */
    public int $total = 0;

    public int $perPage = 1;

    public string $route = '';

    /**
     * Query parameters to carry over, so a filtered list stays filtered.
     *
     * @var array<string, mixed>
     */
    public array $routeParams = [];

    public string $label = 'Pagination';

    public int $pages {
        get => max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }
}
