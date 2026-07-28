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
 * Table name: "user" is a reserved word in PostgreSQL. Doctrine can quote it,
 * but every hand-written query would then need the quotes too, so the table is
 * named app_user once and for all.
 *
 * This entity breaks the public-property rule of the project in three places,
 * and only because two interfaces demand it: getRoles(), getUserIdentifier()
 * and getPassword() are contracts of the security component, not accessors we
 * chose to write.
 *
 * No repositoryClass: the Doctrine user provider queries by email on its own and
 * nothing else needs a custom query yet.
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

    /**
     * Account policy, in one place. RegistrationInput and CreateAdminCommand read
     * these rather than repeat the numbers, so the web form and the console can
     * never disagree on what a valid account is.
     */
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
     * private(set) plus an explicitly named mutator: a public property would let
     * `$user->password = $plainPassword` compile, and nothing would ever tell us.
     *
     * Nullable because it cannot be set before the object exists: hashing goes
     * through hashPassword($user, $plain), the algorithm being configured per
     * class. So a User is built, then given its hash, in that order.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public private(set) ?string $password = null;

    /**
     * Extra roles only. ROLE_USER is added by getRoles() and never stored, so a
     * row cannot exist with an empty role set.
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

    /**
     * Required by UserInterface.
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        return [...$this->roles, self::ROLE_USER];
    }

    /** Required by UserInterface: what the firewall logs in with. */
    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /** Required by PasswordAuthenticatedUserInterface. */
    public function getPassword(): ?string
    {
        return $this->password;
    }
}
