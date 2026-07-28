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
 * The single action of the project that turns a form into a new row, hence the
 * invokable controller.
 *
 * The plain password lives in the RegistrationInput and in the hasher call, and
 * nowhere else: it is never assigned to the entity, so it cannot be flushed by
 * accident.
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
     * createView() itself, and answers 422 instead of 200 when it finds a
     * submitted invalid form among the parameters — the very behaviour
     * AbstractController::render() had, kept without the render() call.
     *
     * @return array<string, mixed>|Response
     */
    #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
    #[Template('security/register.html.twig')]
    public function __invoke(Request $request, #[CurrentUser] ?User $currentUser): array|Response
    {
        // Not an access check — this page protects nothing. It guards against a
        // back button landing a logged in player on the form: submitting it would
        // create a second account and silently log them into it, away from their
        // own history.
        if (null !== $currentUser) {
            return $this->redirectToRoute('app_home');
        }

        $input = new RegistrationInput();
        $form = $this->createForm(RegistrationFormType::class, $input);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user = new User($input->email, $input->nickname);
            // hashPassword takes the User because the algorithm is configured per
            // class: the entity decides how it is hashed, not the caller.
            $user->changePassword($this->passwordHasher->hashPassword($user, $input->plainPassword));

            $this->entityManager->persist($user);
            $this->entityManager->flush();

            $this->addFlash('success', \sprintf('Bienvenue, %s ! Ton compte est créé.', $user->nickname));

            // Logging in here rather than redirecting to /login: the password was
            // just typed twice, asking for it a third time buys nothing.
            $this->security->login($user);

            return $this->redirectToRoute('app_home');
        }

        return ['form' => $form];
    }
}
