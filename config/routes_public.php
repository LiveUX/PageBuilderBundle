<?php

declare(strict_types=1);

use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->add('liveux_page_builder_form_submit', '/form/submit')
        ->controller([PublicInteractionController::class, 'submitForm'])
        ->methods(['POST']);

    $routes->add('liveux_page_builder_track', '/track')
        ->controller([PublicInteractionController::class, 'trackInteraction'])
        ->methods(['POST']);
};
