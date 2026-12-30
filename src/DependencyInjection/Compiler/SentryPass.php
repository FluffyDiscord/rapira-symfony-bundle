<?php

namespace FluffyDiscord\RapiraBundle\DependencyInjection\Compiler;

use FluffyDiscord\RapiraBundle\Sentry\ContextSentry;
use FluffyDiscord\RapiraBundle\Sentry\HubSentry;
use FluffyDiscord\RapiraBundle\Sentry\SentryInterface;
use Sentry\SentryBundle\Sentry;
use Sentry\State\HubInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

class SentryPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $hasContexts = $container->has(Sentry::class);
        if ($hasContexts) {
            $container->register(SentryInterface::class, ContextSentry::class)->addArgument(new Reference(Sentry::class));

            return;
        }

        $hasHub = $container->has(HubInterface::class);
        if ($hasHub) {
            $container->register(SentryInterface::class, HubSentry::class)->addArgument(new Reference(HubInterface::class));
        }
    }
}
