<?php

use FluffyDiscord\RapiraBundle\Worker\GrpcDispatcherInterface;
use FluffyDiscord\RapiraBundle\Worker\GrpcWorker;
use FluffyDiscord\RapiraBundle\Worker\RapiraGrpcDispatcher;
use Sentry\State\HubInterface as SentryHubInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\KernelInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services
        ->set(RapiraGrpcDispatcher::class)
    ;
    $services->alias(GrpcDispatcherInterface::class, RapiraGrpcDispatcher::class);

    $services
        ->set(GrpcWorker::class)
        ->public()
        ->args([
            service(KernelInterface::class),
            service(GrpcDispatcherInterface::class),
            service(SentryHubInterface::class)->nullOnInvalid(),
        ])
    ;
};
