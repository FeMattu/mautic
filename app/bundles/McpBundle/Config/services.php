<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use Mautic\McpBundle\Security\Permissions\McpPermissions;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    $excludes = [
        'OAuth/Model',
        'OAuth/Scope/ScopeDefinition.php',
        'Service/McpTool.php',
    ];

    $services->load('Mautic\\McpBundle\\', '../')
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, $excludes)).'}');

    $services->load('Mautic\\McpBundle\\Security\\', '../Security/*.php');

    $services->set(McpPermissions::class);

    $services->load('Mautic\\McpBundle\\Entity\\', '../Entity/*Repository.php');

    $services->load('Mautic\\McpBundle\\Controller\\', '../Controller')
        ->tag('controller.service_arguments');
};
