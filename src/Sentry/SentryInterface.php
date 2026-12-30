<?php

namespace FluffyDiscord\RapiraBundle\Sentry;

interface SentryInterface
{
    public function startContext(): void;

    public function endContext(): void;

    public function captureException(\Throwable $throwable): void;
}
