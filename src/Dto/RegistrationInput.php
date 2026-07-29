<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\User;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What the registration form collects, before any of it becomes a User.
 *
 * The form binds here and not to the entity so that the plain password never
 * gets a place on User, one assignment away from being flushed in clear.
 *
 * The bounds come from User: the entity owns the account policy, this class only
 * restates it with messages written for the player.
 */
#[UniqueEntity(fields: ['email'], entityClass: User::class, message: 'Un compte existe déjà avec cette adresse.')]
#[UniqueEntity(fields: ['nickname'], entityClass: User::class, message: 'Ce pseudo est déjà pris.')]
final class RegistrationInput
{
    #[Assert\NotBlank(message: 'Renseigne ton adresse e-mail.')]
    #[Assert\Email(message: 'Cette adresse e-mail n\'est pas valide.')]
    #[Assert\Length(max: User::EMAIL_MAX_LENGTH)]
    public string $email = '';

    #[Assert\NotBlank(message: 'Choisis un pseudo.')]
    #[Assert\Length(
        min: User::NICKNAME_MIN_LENGTH,
        max: User::NICKNAME_MAX_LENGTH,
        minMessage: 'Le pseudo fait au moins {{ limit }} caractères.',
        maxMessage: 'Le pseudo fait au plus {{ limit }} caractères.',
    )]
    public string $nickname = '';

    #[Assert\NotBlank(message: 'Choisis un mot de passe.')]
    // k-anonymity: only the first five characters of the SHA-1 leave the server.
    #[Assert\NotCompromisedPassword(message: 'Ce mot de passe apparaît dans une fuite de données connue. Choisis-en un autre.')]
    #[Assert\Length(
        min: User::PASSWORD_MIN_LENGTH,
        // Symfony's hasher refuses anything past 4096 bytes, so a very long input
        // cannot become a CPU exhaustion vector.
        max: 4096,
        minMessage: 'Le mot de passe fait au moins {{ limit }} caractères.',
    )]
    public string $plainPassword = '';
}
