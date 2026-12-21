<?php

namespace FluffyDiscord\RapiraBundle\Runtime;

use FluffyDiscord\RapiraBundle\ErrorHandler\DebugErrorPage;
use FluffyDiscord\RapiraBundle\Worker\AbstractWorker;
use FluffyDiscord\RapiraBundle\Worker\GrpcWorker;
use FluffyDiscord\RapiraBundle\Worker\HttpWorker;
use Rapira\Exception\ClosedException;
use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\ClientStreamingCall;
use Rapira\Grpc\GrpcDispatcher;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\Status;
use Rapira\Grpc\StatusCode;
use Rapira\Grpc\UnaryCall;
use Rapira\Http\Exchange;
use Rapira\Http\HttpDispatcher;
use Rapira\LogLevel;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Runtime\RunnerInterface;

readonly class Runner implements RunnerInterface
{
    public function __construct(
        private KernelInterface $kernel,
    )
    {
    }

    public function run(): int
    {
        $this->setWorkerRuntimeMode();

        $dispatcher = \Rapira\get_dispatcher();
        assert($dispatcher instanceof HttpDispatcher || $dispatcher instanceof GrpcDispatcher);

        $isDebug = $this->kernel->isDebug();
        if ($isDebug) {
            $this->serveOneUnit($dispatcher);

            return 0;
        }

        $this->kernel->boot();
        $this->getWorker($dispatcher)->start();

        return 0;
    }

    /**
     * @invariant The unit arrives before the kernel boots, so the app always runs the code on disk. Rapira then starts
     *            a new app instance for the next unit.
     */
    private function serveOneUnit(HttpDispatcher|GrpcDispatcher $dispatcher): void
    {
        // @mago-expect lint:no-ini-set
        ini_set('opcache.revalidate_freq', '0');

        try {
            $unit = $dispatcher->receive();
        } catch (ClosedException) {
            return;
        }

        try {
            $this->kernel->boot();
            $worker = $this->getWorker($dispatcher);
        } catch (\Throwable $throwable) {
            $this->answerBootFailure($unit, $throwable);

            return;
        }

        $worker->serveOnce($unit);
    }

    private function answerBootFailure(Exchange|UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall $unit, \Throwable $throwable): void
    {
        \Rapira\log('[rapira-symfony] ' . (string) $throwable, LogLevel::Error);

        if (!$unit instanceof Exchange) {
            $unit->fail(new Status(StatusCode::Internal, $throwable->getMessage()));

            return;
        }

        $unit->writeHead(500, ['content-type' => ['text/html; charset=utf-8']]);
        $unit->writeBody(DebugErrorPage::render($throwable), true);
    }

    private function getWorker(HttpDispatcher|GrpcDispatcher $dispatcher): AbstractWorker
    {
        $workerClass = $dispatcher instanceof GrpcDispatcher ? GrpcWorker::class : HttpWorker::class;

        $container = $this->kernel->getContainer();
        $hasWorker = $container->has($workerClass);
        if (!$hasWorker) {
            throw new \LogicException('Rapira serves gRPC, but the bundle registers gRPC only with "google/protobuf" or "ext-protobuf" installed.');
        }

        $worker = $container->get($workerClass);
        assert($worker instanceof AbstractWorker);

        return $worker;
    }

    private function setWorkerRuntimeMode(): void
    {
        $runtimeMode = 'web=1&worker=1';

        $_SERVER['APP_RUNTIME_MODE'] = $runtimeMode;
        $_ENV['APP_RUNTIME_MODE'] = $runtimeMode;
    }
}
