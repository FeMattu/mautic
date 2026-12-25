<?php

declare(strict_types=1);

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\ServiceRepositoryCompilerPass;
use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use MauticPlugin\MauticMetaBundle\Infrastructure\GraphTransport;
use MauticPlugin\MauticMetaBundle\Infrastructure\MetaGraphClient;
use MauticPlugin\MauticMetaBundle\Infrastructure\MetaGraphClientInterface;
use MauticPlugin\MauticMetaBundle\Infrastructure\TransportResolver;
use MauticPlugin\MauticMetaBundle\Application\Queue\ChannelDispatchers;
use MauticPlugin\MauticMetaBundle\Application\Queue\NoopChannelDispatcher;
use MauticPlugin\MauticMetaBundle\Application\Support\InboxIntegrationInterface;
use MauticPlugin\MauticMetaBundle\Application\Support\NoopInboxIntegration;
use MauticPlugin\MauticMetaBundle\Domain\AssetType;
use MauticPlugin\MauticMetaBundle\Security\CredentialVault;
use MauticPlugin\MauticMetaBundle\Security\WebhookSignatureVerifier;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    $excludes = MauticCoreExtension::DEFAULT_EXCLUDES;
    $excludes[] = 'Application/Connection/ConnectionCredentials.php';
    $excludes[] = 'Application/Instagram/InstagramMediaResolveException.php';
    $excludes[] = 'Application/Instagram/InstagramPageNotLinkedException.php';
    $excludes[] = 'Application/Instagram/InstagramPermalink.php';
    $excludes[] = 'Application/WhatsApp/WhatsAppSendResult.php';
    $excludes[] = 'Infrastructure/MetaGraphApiException.php';

    $services->load('MauticPlugin\\MauticMetaBundle\\', '../')
        ->exclude('../{'.implode(',', $excludes).'}');

    $services->load('MauticPlugin\\MauticMetaBundle\\Entity\\', '../Entity/*Repository.php')
        ->tag(ServiceRepositoryCompilerPass::REPOSITORY_SERVICE_TAG);

    $services->set(CredentialVault::class);
    $services->set(WebhookSignatureVerifier::class);
    $services->alias(MetaGraphClientInterface::class, MetaGraphClient::class);
    $services->alias(InboxIntegrationInterface::class, NoopInboxIntegration::class);
    // A tag e o ponto de extensao: um transporte de outro plugin entra pelo
    // proprio asset_type, sem que o resolvedor ou este arquivo mudem depois.
    $services->set(GraphTransport::class)
        ->tag(TransportResolver::TAG, ['asset_type' => AssetType::WhatsAppPhoneNumber->value]);
    $services->set(TransportResolver::class)
        ->args([tagged_iterator(TransportResolver::TAG, 'asset_type')]);
    // Mesmo desenho para os canais fora do Graph: o Multi Mail entra pela tag do e-mail.
    // O fallback e explicito: o load() de outro bundle pode apelidar a interface com o
    // despachante dele, e um asset sem despachante proprio tem de falhar, nao ir para la.
    $services->set(ChannelDispatchers::class)
        ->args([tagged_iterator(ChannelDispatchers::TAG, 'asset_type'), service(NoopChannelDispatcher::class)]);
};
