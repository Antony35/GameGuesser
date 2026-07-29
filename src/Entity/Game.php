<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\GameRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: GameRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_game_slug', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'uniq_game_rawg_id', columns: ['rawg_id'])]
// On the slug and not the title: two titles differing only by punctuation
// collapse onto the same slug, which is what the unique index protects.
// GameFormType maps the violation back to the title, the field an admin types.
#[UniqueEntity(fields: ['slug'], message: 'Un jeu portant ce titre existe déjà.')]
final class Game
{
    /** What a valid game is, stated once for the web form and the importer. */
    public const int TITLE_MAX_LENGTH = 255;
    public const int RELEASE_YEAR_MIN = 1970;
    public const int RELEASE_YEAR_MAX = 2100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    /** Cover file name inside %app.covers_dir%. */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $localImage = null;

    /** Original RAWG URL, kept so a cover can be downloaded again later. */
    #[ORM\Column(length: 512, nullable: true)]
    #[Assert\Url]
    public ?string $imageUrl = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: self::RELEASE_YEAR_MIN, max: self::RELEASE_YEAR_MAX)]
    public ?int $releaseYear = null;

    /** @var Collection<int, Genre> */
    #[ORM\ManyToMany(targetEntity: Genre::class)]
    public private(set) Collection $genres;

    /** @var Collection<int, Platform> */
    #[ORM\ManyToMany(targetEntity: Platform::class)]
    public private(set) Collection $platforms;

    public function __construct(
        #[ORM\Column(length: self::TITLE_MAX_LENGTH)]
        #[Assert\NotBlank]
        #[Assert\Length(max: self::TITLE_MAX_LENGTH)]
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

    /**
     * The four methods below are what let the admin form write two `private(set)`
     * collections: PropertyAccess refuses to assign one, but given an add/remove
     * pair it applies the difference through them — which is also the only way
     * Doctrine sees an addition and a removal as such.
     */
    public function addGenre(Genre $genre): void
    {
        if (!$this->genres->contains($genre)) {
            $this->genres->add($genre);
        }
    }

    public function removeGenre(Genre $genre): void
    {
        $this->genres->removeElement($genre);
    }

    public function addPlatform(Platform $platform): void
    {
        if (!$this->platforms->contains($platform)) {
            $this->platforms->add($platform);
        }
    }

    public function removePlatform(Platform $platform): void
    {
        $this->platforms->removeElement($platform);
    }

    /** A game without a cover cannot be guessed, so the draw leaves it out. */
    public bool $playable {
        get => null !== $this->localImage;
    }
}
