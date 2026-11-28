<?php

namespace FluffyDiscord\RapiraBundle\Worker;

use FluffyDiscord\RapiraBundle\Event\Worker\WorkerRequestFinishedEvent;
use Rapira\Exception\RapiraThrowable;
use Rapira\Http\Request as RapiraRequest;
use Rapira\LogLevel;
use Sentry\State\HubInterface as SentryHubInterface;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\RebootableInterface;

trait WorkerLifecycleTrait
{
    private readonly KernelInterface $kernel;

    private EventDispatcherInterface $eventDispatcher;

    private ?ServicesResetterInterface $servicesResetter;

    private readonly ?SentryHubInterface $sentryHub;

    private int $outputBufferLevel = 0;

    private function beginUnitOfWork(): void
    {
        $this->outputBufferLevel = ob_get_level();
        ob_start();

        $this->sentryHub?->pushScope();

        // @invariant The previous unit may have shut down or rebooted the kernel: getContainer()
        // throws until it boots, and the bound services must follow the new container.
        $this->kernel->boot();
        $this->rebindToCurrentContainer();
    }

    private function dropStrayOutput(): void
    {
        while (ob_get_level() > $this->outputBufferLevel) {
            $strayOutput = ob_get_clean();
            $hasStrayOutput = \is_string($strayOutput) && $strayOutput !== '';
            if ($hasStrayOutput) {
                $this->log('dropped output printed outside the response: ' . $strayOutput);
            }
        }
    }

    private function finishRequestAndResetServices(?RapiraRequest $finishedRequest): void
    {
        $this->eventDispatcher->dispatch(new WorkerRequestFinishedEvent($finishedRequest));
        $this->servicesResetter?->reset();
    }

    private function endUnitOfWork(bool $failed): void
    {
        $isRebootable = $this->kernel instanceof RebootableInterface;
        if ($failed && $isRebootable) {
            $this->kernel->reboot(null);
        }

        $this->sentryHub?->getClient()?->flush();
        $this->sentryHub?->popScope();
    }

    private function logClosedByHost(string $unitName, RapiraThrowable $throwable): void
    {
        $this->log(sprintf('%s closed by host: %s "%s" at %s:%d', $unitName, $throwable::class, $throwable->getMessage(), $throwable->getFile(), $throwable->getLine()));
    }

    private function log(string $message, LogLevel $level = LogLevel::Info): void
    {
        if (\function_exists('Rapira\log')) {
            \Rapira\log('[rapira-symfony] ' . $message, $level);

            return;
        }

        error_log('[rapira-symfony] ' . $message);
    }

    private function rebindToCurrentContainer(): void
    {
        $servicesResetter = $this->findContainerService('services_resetter');
        if ($servicesResetter instanceof ServicesResetterInterface) {
            $this->servicesResetter = $servicesResetter;
        }

        $eventDispatcher = $this->findContainerService('event_dispatcher');
        if ($eventDispatcher instanceof EventDispatcherInterface) {
            $this->eventDispatcher = $eventDispatcher;
        }
    }

    private function findContainerService(string $id): ?object
    {
        $container = $this->kernel->getContainer();

        $hasService = $container->has($id);
        if (!$hasService) {
            return null;
        }

        return $container->get($id);
    }
}
