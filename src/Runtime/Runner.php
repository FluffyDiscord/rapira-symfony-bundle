<?php

namespace FluffyDiscord\RapiraBundle\Runtime;

use FluffyDiscord\RapiraBundle\Worker\GrpcWorker;
use FluffyDiscord\RapiraBundle\Worker\HttpWorker;
use Rapira\Grpc\GrpcDispatcher;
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

        $this->kernel->boot();

        $worker = $this->getWorker();
        $worker->start();

        return 0;
    }

    private function getWorker(): HttpWorker|GrpcWorker
    {
        $dispatcher = \Rapira\get_dispatcher();
        $workerClass = $dispatcher instanceof GrpcDispatcher ? GrpcWorker::class : HttpWorker::class;

        $worker = $this->kernel->getContainer()->get($workerClass);
        assert($worker instanceof HttpWorker || $worker instanceof GrpcWorker);

        return $worker;
    }

    private function setWorkerRuntimeMode(): void
    {
        $runtimeMode = 'web=1&worker=1';

        $_SERVER['APP_RUNTIME_MODE'] = $runtimeMode;
        $_ENV['APP_RUNTIME_MODE'] = $runtimeMode;
    }
}
