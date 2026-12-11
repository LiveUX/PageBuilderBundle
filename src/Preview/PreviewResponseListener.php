<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Preview;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Draft previews must never be cached by proxies/CDNs or indexed by search engines.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
final class PreviewResponseListener
{
    public function __invoke(ResponseEvent $event): void
    {
        if ($event->getRequest()->attributes->get(PreviewContext::REQUEST_ATTRIBUTE) !== true) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
    }
}
