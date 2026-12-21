<?php

namespace FluffyDiscord\RapiraBundle\Worker;

use FluffyDiscord\RapiraBundle\Event\Worker\WorkerRequestFinishedEvent;
use Rapira\Exception\RapiraThrowable;
use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\ClientStreamingCall;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\UnaryCall;
use Rapira\Http\Exchange;
use Rapira\Http\Request as RapiraRequest;
use Rapira\LogLevel;
use Sentry\State\HubInterface as SentryHubInterface;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\RebootableInterface;

/**
 * @invariant Container services are read from the kernel when used, never kept: a unit that
 *            fails reboots the kernel, and the next unit must see the new container's services.
 */
abstract class AbstractWorker
{
    private int $outputBufferLevel = 0;

    public function __construct(
        protected readonly KernelInterface     $kernel,
        protected readonly ?SentryHubInterface $sentryHub,
    )
    {
    }

    abstract public function start(): void;

    /**
     * Boots the app for one unit that already arrived, so it runs the code on disk.
     */
    abstract public function serveOnce(Exchange|UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall $unit): void;

    protected function beginUnitOfWork(): void
    {
        $this->outputBufferLevel = ob_get_level();
        ob_start();

        $this->sentryHub?->pushScope();

        // @invariant The previous unit may have shut down or rebooted the kernel: getContainer()
        // throws until it boots.
        $this->kernel->boot();
    }

    protected function dropStrayOutput(): void
    {
        while (ob_get_level() > $this->outputBufferLevel) {
            $strayOutput = ob_get_clean();
            $hasStrayOutput = \is_string($strayOutput) && $strayOutput !== '';
            if ($hasStrayOutput) {
                $this->log('dropped output printed outside the response: ' . $strayOutput);
            }
        }
    }

    protected function finishUnitOfWork(?RapiraRequest $finishedRequest): void
    {
        $this->getEventDispatcher()->dispatch(new WorkerRequestFinishedEvent($finishedRequest));
        $this->resetServices();
    }

    protected function endUnitOfWork(bool $failed): void
    {
        $isRebootable = $this->kernel instanceof RebootableInterface;
        if ($failed && $isRebootable) {
            $this->kernel->reboot(null);
        }

        $this->sentryHub?->getClient()?->flush();
        $this->sentryHub?->popScope();
    }

    protected function getEventDispatcher(): EventDispatcherInterface
    {
        $eventDispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($eventDispatcher instanceof EventDispatcherInterface);

        return $eventDispatcher;
    }

    private function resetServices(): void
    {
        $container = $this->kernel->getContainer();

        $hasServicesResetter = $container->has('services_resetter');
        if (!$hasServicesResetter) {
            return;
        }

        $servicesResetter = $container->get('services_resetter');
        assert($servicesResetter instanceof ServicesResetterInterface);
        $servicesResetter->reset();
    }

    protected function logClosedByHost(string $unitName, RapiraThrowable $throwable): void
    {
        $this->log(sprintf('%s closed by host: %s "%s" at %s:%d', $unitName, $throwable::class, $throwable->getMessage(), $throwable->getFile(), $throwable->getLine()));
    }

    protected function log(string $message, LogLevel $level = LogLevel::Info): void
    {
        $isInsideRapira = \function_exists('Rapira\log');
        if ($isInsideRapira) {
            \Rapira\log('[rapira-symfony] ' . $message, $level);

            return;
        }

        error_log('[rapira-symfony] ' . $message);
    }
}
