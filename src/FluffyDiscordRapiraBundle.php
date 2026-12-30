<?php

namespace FluffyDiscord\RapiraBundle;

use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\GrpcHandlerPass;
use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\ReconnectingSessionHandlerPass;
use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\ResettableHttpCacheStorePass;
use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\SentryPass;
use FluffyDiscord\RapiraBundle\DependencyInjection\FluffyDiscordRapiraExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

class FluffyDiscordRapiraBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new GrpcHandlerPass());
        $container->addCompilerPass(new ReconnectingSessionHandlerPass());
        $container->addCompilerPass(new ResettableHttpCacheStorePass());
        $container->addCompilerPass(new SentryPass());
    }

    public function getContainerExtension(): ?ExtensionInterface
    {
        $this->extension ??= new FluffyDiscordRapiraExtension();
        if ($this->extension === false) {
            return null;
        }

        return $this->extension;
    }
}
