<?php

namespace Sentry\State;

use Sentry\ClientInterface;
use Sentry\EventHint;
use Sentry\EventId;

interface HubInterface
{
    public function getClient(): ?ClientInterface;

    public function pushScope(): Scope;

    public function popScope(): bool;

    public function captureException(\Throwable $exception, ?EventHint $hint = null): ?EventId;
}
