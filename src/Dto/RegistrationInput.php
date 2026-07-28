<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\User;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What the registration form collects, before any of it becomes a User.
 *
 * The form binds to this object rather than to the entity, for two reasons:
 *
 *  - the plain password never touches User. Bound to the entity, it would have
 *    to live there as an unmapped property, one assignment away from being
 *    persisted in clear;
 *  - User has a meaningful constructor (an account without an email makes no
 *    sense). A form needs to instantiate its data_class with no arguments, which
 *    would force an empty_data closure building `new User('', '')`.
 *
 * UniqueEntity carries entityClass because this class is not the entity being
 * checked: the constraint runs the query against User all the same.
 *
 * The bounds come from User: the entity owns the account policy, this class only
 * restates it with messages written for the player. Duplicating the numbers here
 * would let the form and the console disagree on what a valid account is.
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

    /**
     * Never persisted, never logged. The controller hands it to the hasher and
     * drops it.
     */
    #[Assert\NotBlank(message: 'Choisis un mot de passe.')]
    // Checked against haveibeenpwned, over a k-anonymity API: only the first
    // five characters of the SHA-1 leave the server, never the password. Turned
    // off in the test environment by config/packages/validator.yaml, which was
    // already written for a constraint that did not exist yet.
    #[Assert\NotCompromisedPassword(message: 'Ce mot de passe apparaît dans une fuite de données connue. Choisis-en un autre.')]
    #[Assert\Length(
        min: User::PASSWORD_MIN_LENGTH,
        // Symfony's hasher rejects anything past 4096 bytes outright, to keep a
        // very long input from becoming a CPU exhaustion vector.
        max: 4096,
        minMessage: 'Le mot de passe fait au moins {{ limit }} caractères.',
    )]
    public string $plainPassword = '';
}
