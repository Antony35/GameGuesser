<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Answers "please authenticate" in the language the caller asked for.
 *
 * Fixes the debt batch 4 introduced. A failed CSRF token on a play route raises
 * an AuthenticationException, and the form_login entry point turns any of those
 * into a redirect to /login. reveal_controller.js posts with fetch(), follows
 * the redirect, gets the login page with a 200, and dies on response.json().
 *
 * The request says which one it wants: a browser navigating sends Accept:
 * text/html, our fetch() sends Accept: application/json. The redirect is still
 * the right answer for the first, never for the second.
 *
 * The target path is not lost: ExceptionListener stores it before calling this.
 */
final readonly class JsonAwareEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (\in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            return new JsonResponse(
                ['error' => 'Session expirée. Recharge la page.'],
                Response::HTTP_UNAUTHORIZED,
            );
        }

        return new RedirectResponse($this->urlGenerator->generate('app_login'));
    }
}
