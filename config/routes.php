<?php

declare(strict_types=1);

use LiveUX\PageBuilderBundle\Controller\StudioController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->add('liveux_page_builder_studio_index', '/')
        ->controller([StudioController::class, 'index'])
        ->methods(['GET', 'POST']);

    $routes->add('liveux_page_builder_studio_edit', '/edit/{code}')
        ->controller([StudioController::class, 'edit'])
        ->requirements(['code' => '[a-zA-Z0-9_-]+'])
        ->methods(['GET']);

    $routes->add('liveux_page_builder_studio_hierarchy', '/hierarchy/{provider}')
        ->controller([StudioController::class, 'hierarchy'])
        ->requirements(['provider' => '[a-zA-Z0-9._-]+'])
        ->methods(['GET']);
};
