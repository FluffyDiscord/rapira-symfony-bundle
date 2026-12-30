<?php

namespace FluffyDiscord\RapiraBundle\Sentry;

use Sentry\State\HubInterface;

/**
 * @invariant for sentry/sentry-symfony 5, newer versions have no hubs
 */
readonly class HubSentry implements SentryInterface
{
    public function __construct(
        private HubInterface $hub,
    )
    {
    }

    public function startContext(): void
    {
        $this->hub->pushScope();
    }

    public function endContext(): void
    {
        $this->hub->getClient()?->flush();
        $this->hub->popScope();
    }

    public function captureException(\Throwable $throwable): void
    {
        $this->hub->captureException($throwable);
    }
}
