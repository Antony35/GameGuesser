<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A registered player.
 *
 * Table app_user: "user" is reserved in PostgreSQL, and a quoted table would
 * need its quotes repeated in every hand-written query.
 *
 * The three getters at the bottom are the only accessors of this project, and
 * they are contracts of the security component rather than a choice.
 */
#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_user_email', columns: ['email'])]
#[ORM\UniqueConstraint(name: 'uniq_user_nickname', columns: ['nickname'])]
#[UniqueEntity(fields: ['email'], message: 'Un compte existe déjà avec cette adresse.')]
#[UniqueEntity(fields: ['nickname'], message: 'Ce pseudo est déjà pris.')]
final class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const string ROLE_USER = 'ROLE_USER';
    public const string ROLE_ADMIN = 'ROLE_ADMIN';

    /** Account policy, read by RegistrationInput and CreateAdminCommand. */
    public const int EMAIL_MAX_LENGTH = 180;
    public const int NICKNAME_MIN_LENGTH = 3;
    public const int NICKNAME_MAX_LENGTH = 30;
    public const int PASSWORD_MIN_LENGTH = 8;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    /**
     * Hashed password, never the one the player typed.
     *
     * private(set) plus a named mutator: a public property would let
     * `$user->password = $plainPassword` compile, and nothing would say so.
     * Nullable because hashPassword() takes the User, so the object exists first
     * and gets its hash second.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public private(set) ?string $password = null;

    /**
     * Extra roles only: getRoles() adds ROLE_USER and never stores it, so a row
     * with an empty role set cannot exist.
     *
     * @var list<string>
     */
    #[ORM\Column]
    public private(set) array $roles = [];

    public function __construct(
        #[ORM\Column(length: self::EMAIL_MAX_LENGTH)]
        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: self::EMAIL_MAX_LENGTH)]
        public string $email,

        /** Public name, the one the leaderboard shows. */
        #[ORM\Column(length: self::NICKNAME_MAX_LENGTH)]
        #[Assert\NotBlank]
        #[Assert\Length(min: self::NICKNAME_MIN_LENGTH, max: self::NICKNAME_MAX_LENGTH)]
        public string $nickname,
    ) {
    }

    public function changePassword(#[\SensitiveParameter] string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    public function promoteToAdmin(): void
    {
        if (!$this->isAdmin()) {
            $this->roles[] = self::ROLE_ADMIN;
        }
    }

    public function isAdmin(): bool
    {
        return \in_array(self::ROLE_ADMIN, $this->roles, true);
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return [...$this->roles, self::ROLE_USER];
    }

    /** What the firewall logs in with. */
    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }
}
