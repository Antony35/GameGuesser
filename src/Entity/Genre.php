<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_genre_name', columns: ['name'])]
#[ORM\UniqueConstraint(name: 'uniq_genre_rawg_id', columns: ['rawg_id'])]
final class Genre
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 100)]
        #[Assert\NotBlank]
        #[Assert\Length(max: 100)]
        public string $name,

        /**
         * RAWG identifier, null for genres created by hand.
         * PostgreSQL treats NULLs as distinct, so the unique index tolerates many of them.
         */
        #[ORM\Column(nullable: true)]
        public ?int $rawgId = null,
    ) {
    }
}
