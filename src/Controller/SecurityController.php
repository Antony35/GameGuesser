<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Login and logout — neither action authenticates anything. form_login does the
 * work in the firewall, before the router is reached.
 */
final class SecurityController extends AbstractController
{
    /**
     * @return array<string, mixed>|Response
     */
    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    #[Template('security/login.html.twig')]
    public function login(AuthenticationUtils $authenticationUtils, #[CurrentUser] ?User $user): array|Response
    {
        // Already logged in: the form would bounce right back here.
        if (null !== $user) {
            return $this->redirectToRoute('app_home');
        }

        return [
            'error' => $this->errorMessage($authenticationUtils->getLastAuthenticationError()),
            'last_email' => $authenticationUtils->getLastUsername(),
        ];
    }

    /**
     * Generic on the credentials, on purpose: naming which of the two was wrong
     * says the other was right. Throttling is the exception — "wait a minute"
     * leaks nothing about whether the account exists, and without it a locked out
     * player reads "wrong password" and keeps trying.
     */
    private function errorMessage(?AuthenticationException $error): ?string
    {
        return match (true) {
            null === $error => null,
            $error instanceof TooManyLoginAttemptsAuthenticationException => 'Trop de tentatives. Réessaie dans une minute.',
            default => 'Adresse e-mail ou mot de passe incorrect.',
        };
    }

    /**
     * POST only: a GET would let a third-party <img> log the player out, and Turbo
     * prefetches links on hover. The body is never reached — the firewall
     * intercepts this path, and the method exists to give the route a name.
     */
    #[Route('/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by the logout key of the firewall.');
    }
}
