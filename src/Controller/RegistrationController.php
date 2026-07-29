<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\RegistrationInput;
use App\Entity\User;
use App\Form\RegistrationFormType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Account creation.
 *
 * The plain password lives in the RegistrationInput and in the hasher call and
 * nowhere else: never assigned to the entity, it cannot be flushed by accident.
 */
final class RegistrationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly Security $security,
    ) {
    }

    /**
     * The form is handed over unrendered: the listener behind #[Template] calls
     * createView() itself and answers 422 when it finds a submitted invalid form.
     *
     * @return array<string, mixed>|Response
     */
    #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
    #[Template('security/register.html.twig')]
    public function __invoke(Request $request, #[CurrentUser] ?User $currentUser): array|Response
    {
        // Not an access check: it guards against a back button landing a logged in
        // player here, where submitting would create a second account and log them
        // into it, away from their own history.
        if (null !== $currentUser) {
            return $this->redirectToRoute('app_home');
        }

        $input = new RegistrationInput();
        $form = $this->createForm(RegistrationFormType::class, $input);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user = new User($input->email, $input->nickname);
            // hashPassword takes the User because the algorithm is configured per
            // class: the entity decides how it is hashed.
            $user->changePassword($this->passwordHasher->hashPassword($user, $input->plainPassword));

            $this->entityManager->persist($user);
            $this->entityManager->flush();

            $this->addFlash('success', \sprintf('Bienvenue, %s ! Ton compte est créé.', $user->nickname));

            // The password was just typed twice; asking a third time buys nothing.
            $this->security->login($user);

            return $this->redirectToRoute('app_home');
        }

        return ['form' => $form];
    }
}
