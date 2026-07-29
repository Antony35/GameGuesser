<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Headers every response carries, whatever produced it.
 *
 * A listener and not a header set per controller: a rule that has to be
 * remembered on each new route is a rule that will be forgotten on one.
 *
 * No Content-Security-Policy for now. AssetMapper serves ES modules and an
 * importmap, so a policy tight enough to be worth writing would need a nonce on
 * every inline script tag — worth doing, not worth improvising.
 */
#[AsEventListener(event: KernelEvents::RESPONSE)]
final readonly class SecurityHeadersListener
{
    public function __invoke(ResponseEvent $event): void
    {
        // Sub-requests share the main response, which is already covered.
        if (!$event->isMainRequest()) {
            return;
        }

        $headers = $event->getResponse()->headers;

        // The cover proxy is the reason this one matters here: it streams a file
        // the browser must never sniff into something executable.
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        // Full URL to this site, origin only to others: a play URL carries a
        // session id, which has no business travelling to RAWG.
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
    }
}
