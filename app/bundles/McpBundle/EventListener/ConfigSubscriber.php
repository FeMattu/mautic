<?php

declare(strict_types=1);

namespace Mautic\McpBundle\EventListener;

use Mautic\ConfigBundle\Event\ConfigBuilderEvent;
use Mautic\McpBundle\Form\Type\ConfigType;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final class ConfigSubscriber
{
    #[AsEventListener(
        event: ConfigBuilderEvent::class,
    )]
    public function onConfigGenerate(ConfigBuilderEvent $event): void
    {
        $event->addForm([
            'bundle'     => 'McpBundle',
            'formAlias'  => 'mcpconfig',
            'formType'   => ConfigType::class,
            'formTheme'  => '@MauticMcp/FormTheme/Config/_config_mcpconfig_widget.html.twig',
            // Only what the form shows: the keys stay out of it.
            'parameters' => array_intersect_key($event->getParametersFromConfig('MauticMcpBundle'), array_flip(ConfigType::PARAMETERS)),
        ]);
    }
}
