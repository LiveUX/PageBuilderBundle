<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Experiment;

use LiveUX\PageBuilderBundle\Renderer\AudienceVisibilityRule;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Persists sticky A/B experiment cookies, sets `Vary: Cookie`, and marks personalized responses private.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -5)]
final class AbCookieResponseListener
{
    private const int COOKIE_TTL = 2592000; // 30 days

    public function __construct(
        private readonly VariantAssigner $assigner,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $isTargeted = $request->attributes->get(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR) === true;
        $pending = $this->assigner->consumePendingCookies();
        if (!$isTargeted && !$this->assigner->hasTouchedCookie() && $pending === []) {
            return;
        }

        $response = $event->getResponse();
        $response->setPrivate();
        $response->setVary('Cookie', false);
        $secure = $request->isSecure();

        foreach ($pending as $name => $variant) {
            $response->headers->setCookie(Cookie::create(
                name: $name,
                value: $variant,
                expire: time() + self::COOKIE_TTL,
                path: '/',
                secure: $secure,
                httpOnly: true,
                sameSite: Cookie::SAMESITE_LAX,
            ));
        }
    }
}
