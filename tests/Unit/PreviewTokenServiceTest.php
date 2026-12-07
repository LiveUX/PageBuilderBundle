<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use PHPUnit\Framework\TestCase;

final class PreviewTokenServiceTest extends TestCase
{
    public function testValidatesSignedTokenAndRejectsTampering(): void
    {
        $service = new PreviewTokenService('super_secret_key_for_tests');
        $key = new PageKey('landing_fuar', 'tr', 'standart');

        $token = $service->generateToken($key, 600);

        self::assertTrue($service->isValid($token, $key));
        self::assertFalse($service->isValid($token . 'x', $key));
        self::assertFalse($service->isValid($token, new PageKey('home', 'tr', 'standart')));
        self::assertFalse($service->isValid('invalid', $key));
    }
}
