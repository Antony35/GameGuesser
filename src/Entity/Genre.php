<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\GenreRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: GenreRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_genre_name', columns: ['name'])]
#[ORM\UniqueConstraint(name: 'uniq_genre_rawg_id', columns: ['rawg_id'])]
final class Genre implements \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    /** @var Collection<int, Game> */
    #[ORM\ManyToMany(targetEntity: Game::class, mappedBy: 'genres')]
    public private(set) Collection $games;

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
        $this->games = new ArrayCollection();
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
