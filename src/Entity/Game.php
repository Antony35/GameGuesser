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
// On the slug and not on the title: the slug is what the unique index protects,
// and two titles differing only by their punctuation collapse onto the same one.
// Without this constraint the admin form would answer a duplicate with a 500
// from PostgreSQL instead of a message under the field. GameFormType maps the
// violation back to the title, the only field the admin actually types.
#[UniqueEntity(fields: ['slug'], message: 'Un jeu portant ce titre existe déjà.')]
final class Game
{
    /**
     * What a valid game is, stated once.
     *
     * Same reasoning as the account policy living on User: the RAWG import has
     * to leave out an aberrant release year before it ever reaches the
     * validator, and reading these is what stops it from restating 1970 on its
     * own — the web form and the importer cannot drift apart on what a game is.
     */
    public const int TITLE_MAX_LENGTH = 255;
    public const int RELEASE_YEAR_MIN = 1970;
    public const int RELEASE_YEAR_MAX = 2100;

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
    #[Assert\Range(min: self::RELEASE_YEAR_MIN, max: self::RELEASE_YEAR_MAX)]
    public ?int $releaseYear = null;

    /** @var Collection<int, Genre> */
    #[ORM\ManyToMany(targetEntity: Genre::class, inversedBy: 'games')]
    public private(set) Collection $genres;

    /** @var Collection<int, Platform> */
    #[ORM\ManyToMany(targetEntity: Platform::class, inversedBy: 'games')]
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
     * The adder/remover pairs are what let the admin form write the two
     * collections without a setter.
     *
     * PropertyAccess refuses to assign a `private(set)` property, and rightly
     * so. Given a collection and a matching add/remove pair, it stops looking
     * for a setter and applies the difference through these instead — which is
     * also the only way Doctrine sees an addition and a removal as such.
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

    /**
     * A game without a cover cannot be guessed, so the random pick leaves it out.
     *
     * A PHP 8.4 virtual property: no ORM attribute, so Doctrine ignores it and
     * the value is derived on every read rather than stored and kept in sync.
     */
    public bool $playable {
        get => null !== $this->localImage;
    }
}
