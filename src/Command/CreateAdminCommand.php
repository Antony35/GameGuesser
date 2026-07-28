<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Creates the first administrator, or promotes an existing account.
 *
 * There is no way to become an admin from the web interface, and that is the
 * point: the role is granted from a shell on the server, by someone who already
 * has access to it.
 *
 * The password is asked for on a hidden prompt rather than taken as an argument,
 * so it does not end up in the shell history.
 */
#[AsCommand(
    name: 'app:create-admin',
    description: 'Create an administrator account, or promote an existing user',
)]
final class CreateAdminCommand
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email address of the administrator')]
        string $email,
        #[Argument(description: 'Nickname shown on the leaderboard')]
        ?string $nickname = null,
        // SensitiveParameter: without it, any exception thrown below would print
        // the password in its stack trace, and the whole point of the hidden
        // prompt is that it never gets written down.
        #[Option(description: 'Password, prompted for when omitted')]
        #[\SensitiveParameter]
        ?string $password = null,
    ): int {
        $repository = $this->entityManager->getRepository(User::class);
        $user = $repository->findOneBy(['email' => $email]);

        if (null !== $user) {
            if ($user->isAdmin()) {
                $io->warning(\sprintf('%s est déjà administrateur.', $email));

                return Command::SUCCESS;
            }

            $user->promoteToAdmin();
            $this->entityManager->flush();
            $io->success(\sprintf('%s a été promu administrateur.', $email));

            return Command::SUCCESS;
        }

        $nickname ??= $io->ask('Pseudo');
        $password ??= $io->askHidden('Mot de passe');

        if (null === $nickname || null === $password) {
            $io->error('Le pseudo et le mot de passe sont obligatoires.');

            return Command::INVALID;
        }

        $user = new User($email, $nickname);
        $user->promoteToAdmin();

        // The entity carries the account policy, so validating it here means the
        // console cannot create an account the registration form would refuse.
        $errors = array_map(
            static fn (ConstraintViolationInterface $violation): string => \sprintf(
                '%s : %s',
                $violation->getPropertyPath(),
                (string) $violation->getMessage(),
            ),
            iterator_to_array($this->validator->validate($user)),
        );

        // The password never reaches the entity, so its own rule is checked here.
        if (mb_strlen($password) < User::PASSWORD_MIN_LENGTH) {
            $errors[] = \sprintf('password : le mot de passe fait au moins %d caractères.', User::PASSWORD_MIN_LENGTH);
        }

        if ([] !== $errors) {
            // One block rather than one per violation: SymfonyStyle::error takes
            // a list and frames it as a single message.
            $io->error($errors);

            return Command::INVALID;
        }

        $user->changePassword($this->passwordHasher->hashPassword($user, $password));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(\sprintf('Administrateur « %s » créé (%s).', $nickname, $email));

        return Command::SUCCESS;
    }
}
