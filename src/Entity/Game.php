<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\GameRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: GameRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_game_slug', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'uniq_game_rawg_id', columns: ['rawg_id'])]
final class Game implements \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    /**
     * Cover file name inside %app.covers_dir%. A game without a cover cannot be
     * played, so the random pick filters those out.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $localImage = null;

    /** Original RAWG URL, kept so a cover can be downloaded again later. */
    #[ORM\Column(length: 512, nullable: true)]
    #[Assert\Url]
    public ?string $imageUrl = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 1970, max: 2100)]
    public ?int $releaseYear = null;

    /** @var Collection<int, Genre> */
    #[ORM\ManyToMany(targetEntity: Genre::class, inversedBy: 'games')]
    public private(set) Collection $genres;

    /** @var Collection<int, Platform> */
    #[ORM\ManyToMany(targetEntity: Platform::class, inversedBy: 'games')]
    public private(set) Collection $platforms;

    public function __construct(
        #[ORM\Column(length: 255)]
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string $title,

        #[ORM\Column(length: 255)]
        #[Assert\NotBlank]
        public string $slug,

        /** Import idempotency key, null for games created by hand. */
        #[ORM\Column(nullable: true)]
        public ?int $rawgId = null,
    ) {
        $this->genres = new ArrayCollection();
        $this->platforms = new ArrayCollection();
    }

    public function addGenre(Genre $genre): void
    {
        if (!$this->genres->contains($genre)) {
            $this->genres->add($genre);
        }
    }

    public function addPlatform(Platform $platform): void
    {
        if (!$this->platforms->contains($platform)) {
            $this->platforms->add($platform);
        }
    }

    public function isPlayable(): bool
    {
        return null !== $this->localImage;
    }

    public function __toString(): string
    {
        return $this->title;
    }
}
