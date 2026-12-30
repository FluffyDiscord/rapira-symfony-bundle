<?php

namespace FluffyDiscord\RapiraBundle\Sentry;

use Sentry\SentryBundle\Sentry;

/**
 * @invariant for sentry/sentry-symfony 6 and newer, which has no hubs
 */
readonly class ContextSentry implements SentryInterface
{
    public function __construct(
        private Sentry $sentry,
    )
    {
    }

    public function startContext(): void
    {
        $this->sentry->startContext();
    }

    public function endContext(): void
    {
        $this->sentry->endContext();
    }

    public function captureException(\Throwable $throwable): void
    {
        $this->sentry->captureException($throwable);
    }
}
