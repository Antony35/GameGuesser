<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Login and logout.
 *
 * Neither action authenticates anything: form_login does the work in the
 * firewall, before the router is ever reached. login() only renders the form and
 * replays the last error, logout() is never executed at all.
 */
final class SecurityController extends AbstractController
{
    /**
     * The return type is array|Response because the redirect below is a Response
     * like any other: the listener behind #[Template] steps aside as soon as the
     * controller hands back one, and only renders when it gets an array.
     *
     * @return array<string, mixed>|Response
     */
    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    #[Template('security/login.html.twig')]
    public function login(AuthenticationUtils $authenticationUtils, #[CurrentUser] ?User $user): array|Response
    {
        // Already logged in: the form would submit against the firewall and
        // bounce right back here.
        if (null !== $user) {
            return $this->redirectToRoute('app_home');
        }

        return [
            // Kept by the firewall so a failed attempt can be shown after the
            // redirect. The message stays generic on purpose: telling the
            // visitor which of the two was wrong tells them the other was right.
            'error' => $authenticationUtils->getLastAuthenticationError(),
            'last_email' => $authenticationUtils->getLastUsername(),
        ];
    }

    /**
     * POST only: a GET would let a third-party site log the player out with a
     * plain <img> tag, and Turbo Drive prefetches links on hover.
     *
     * The body is never reached — the firewall intercepts this path. The method
     * exists to give the route a name.
     */
    #[Route('/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by the logout key of the firewall.');
    }
}
