<?php

namespace FluffyDiscord\RapiraBundle;

use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\GrpcHandlerPass;
use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\ReconnectingSessionHandlerPass;
use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\ResettableHttpCacheStorePass;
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
    }

    public function getContainerExtension(): ?ExtensionInterface
    {
        if ($this->extension === null) {
            $this->extension = new FluffyDiscordRapiraExtension();
        }

        return $this->extension ?: null;
    }
}
