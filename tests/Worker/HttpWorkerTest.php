<?php

namespace FluffyDiscord\RapiraBundle\Tests\Worker;

use FluffyDiscord\RapiraBundle\Event\Worker\WorkerResponseSentEvent;
use FluffyDiscord\RapiraBundle\Factory\SymfonyRequestFactory;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingExchange;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingServicesResetter;
use FluffyDiscord\RapiraBundle\Tests\Double\ScriptedDispatcher;
use FluffyDiscord\RapiraBundle\Tests\Double\WorkerKernelInterface;
use FluffyDiscord\RapiraBundle\Tests\RapiraTestCase;
use FluffyDiscord\RapiraBundle\Worker\HttpWorker;
use Rapira\Http\Exchange;
use Rapira\Http\Multipart;
use Rapira\Http\UploadedFile as RapiraUploadedFile;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\DebugHandlersListener;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;

class HttpWorkerTest extends RapiraTestCase
{
    public function testHappyPathHandlesEveryExchangeAndTerminates(): void
    {
        $exchanges = [
            new RecordingExchange($this->makeRequest(target: '/a')),
            new RecordingExchange($this->makeRequest(target: '/b')),
            new RecordingExchange($this->makeRequest(target: '/c')),
        ];

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());
        $kernel->method('handle')->willReturnCallback(fn(Request $request) => new Response('body:' . $request->getPathInfo()));
        $kernel->expects(self::exactly(3))->method('terminate');
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, $exchanges)->start();

        foreach ($exchanges as $exchange) {
            self::assertInstanceOf(RecordingExchange::class, $exchange);
            self::assertSame(200, $exchange->heads[0]['status']);
            self::assertTrue($exchange->isFinalized());
        }
        self::assertSame('body:/a', $exchanges[0]->bodyWrites[0]['content']);
    }

    public function testUploadsLiveThroughTerminateAndAreRemovedAfterwards(): void
    {
        $spool = (string) tempnam(sys_get_temp_dir(), 'rapira-up-');
        file_put_contents($spool, 'png');
        $upload = new RapiraUploadedFile('avatar', 'me.png', 'image/png', [], $spool, 3);
        $exchange = new RecordingExchange($this->makeRequest(method: 'POST', body: new Multipart([], [$upload])));

        $uploadPath = '';
        $isUploadPresentOnTerminate = false;

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());
        $kernel->method('handle')->willReturn(new Response('ok'));
        $kernel->expects(self::once())->method('terminate')->willReturnCallback(static function (Request $request) use (&$uploadPath, &$isUploadPresentOnTerminate): void {
            $avatar = $request->files->get('avatar');
            self::assertInstanceOf(UploadedFile::class, $avatar);

            $uploadPath = $avatar->getPathname();
            $isUploadPresentOnTerminate = is_file($uploadPath);
        });

        $this->createWorker($kernel, [$exchange])->start();

        self::assertTrue($isUploadPresentOnTerminate);
        self::assertFileDoesNotExist($uploadPath);
    }

    public function testFinishedRequestIsFreedWithoutTheCycleCollector(): void
    {
        $kernel = new class($this->createContainer()) extends Kernel implements WorkerKernelInterface {
            /** @var \WeakReference<Request>|null */
            public ?\WeakReference $requestReference = null;

            public function __construct(Container $container)
            {
                parent::__construct('test', false);
                $this->container = $container;
            }

            public function registerBundles(): iterable
            {
                return [];
            }

            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
            }

            public function boot(): void
            {
            }

            public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST, bool $catch = true): Response
            {
                $requestEvent = new RequestEvent($this, $request, $type);
                (new DebugHandlersListener())->configure($requestEvent);
                (new SessionListener(new Container()))->onKernelRequest($requestEvent);
                $this->requestReference = \WeakReference::create($request);

                return new Response('ok');
            }

            public function terminateWithException(\Throwable $exception): void
            {
            }
        };

        $errorHandler = new ErrorHandler();
        set_exception_handler([$errorHandler, 'handleException']);
        gc_disable();
        try {
            $this->createWorker($kernel, [new RecordingExchange($this->makeRequest(method: 'POST', body: 'large body'))])->start();
        } finally {
            gc_enable();
            restore_exception_handler();
        }

        self::assertInstanceOf(\WeakReference::class, $kernel->requestReference);
        self::assertNull($kernel->requestReference->get());
    }

    public function testThrowableWritesFiveHundredAndRebootsKernel(): void
    {
        $exchange = new RecordingExchange($this->makeRequest());

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());
        $kernel->method('handle')->willThrowException(new \RuntimeException('handler blew up'));
        $kernel->expects(self::once())->method('reboot')->with(null);
        $kernel->expects(self::never())->method('terminate');

        $this->createWorker($kernel, [$exchange])->start();

        self::assertSame(500, $exchange->heads[0]['status']);
    }

    public function testHostClosedExchangeIsSwallowedWithoutRebooting(): void
    {
        $closed = new RecordingExchange($this->makeRequest(target: '/closed'), throwWorkDiscardedOnBodyWrite: 1);
        $healthy = new RecordingExchange($this->makeRequest(target: '/healthy'));

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());
        $kernel->method('handle')->willReturn(new Response('ok'));
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$closed, $healthy])->start();

        self::assertCount(1, $closed->heads);
        self::assertFalse($closed->isFinalized());
        self::assertTrue($healthy->isFinalized());
    }

    public function testResetAfterARebootTargetsTheNewContainer(): void
    {
        $bootResetter = new RecordingServicesResetter();
        $rebootedResetter = new RecordingServicesResetter();

        $liveContainer = $this->createContainer($bootResetter);
        $rebootedContainer = $this->createContainer($rebootedResetter);
        $bootResetCountAtReboot = 0;

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(static function (Request $request): Response {
            if ($request->getPathInfo() === '/boom') {
                throw new \RuntimeException('handler blew up');
            }

            return new Response('ok');
        });
        $kernel->expects(self::once())->method('reboot')->willReturnCallback(static function () use (&$liveContainer, &$bootResetCountAtReboot, $rebootedContainer, $bootResetter): void {
            $bootResetCountAtReboot = $bootResetter->resetCount;
            $liveContainer = $rebootedContainer;
        });
        $kernel->method('getContainer')->willReturnCallback(static function () use (&$liveContainer): Container {
            return $liveContainer;
        });

        $exchanges = [
            new RecordingExchange($this->makeRequest(target: '/before')),
            new RecordingExchange($this->makeRequest(target: '/boom')),
            new RecordingExchange($this->makeRequest(target: '/after')),
        ];

        $this->createWorker($kernel, $exchanges)->start();

        self::assertSame(2, $bootResetCountAtReboot, 'the failed request is reset before the reboot drops its container');
        self::assertSame(2, $bootResetter->resetCount, 'the boot container is reset while it is the live one');
        self::assertSame(1, $rebootedResetter->resetCount, 'the rebooted container is reset once the reboot replaced it');
    }

    public function testStrayOutputIsDroppedAndBuffersAreRestored(): void
    {
        $kernel = $this->createStub(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());
        $kernel->method('handle')->willReturnCallback(static function (): Response {
            echo 'stray-output';
            ob_start();
            echo 'unclosed-buffer';

            return new Response('ok');
        });

        $exchange = new RecordingExchange($this->makeRequest());
        $outputBufferLevel = ob_get_level();

        $this->createWorker($kernel, [$exchange])->start();

        self::assertSame($outputBufferLevel, ob_get_level());
        self::assertSame('ok', $exchange->bodyWrites[0]['content']);
    }

    public function testWorkerEventsAfterARebootReachTheNewContainersDispatcher(): void
    {
        $rebootedDispatcher = new EventDispatcher();
        $responsesSeenAfterReboot = 0;
        $rebootedDispatcher->addListener(WorkerResponseSentEvent::class, static function () use (&$responsesSeenAfterReboot): void {
            $responsesSeenAfterReboot++;
        });

        $liveContainer = $this->createContainer();
        $rebootedContainer = $this->createContainer(eventDispatcher: $rebootedDispatcher);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(static function (Request $request): Response {
            if ($request->getPathInfo() === '/boom') {
                throw new \RuntimeException('handler blew up');
            }

            return new Response('ok');
        });
        $kernel->expects(self::once())->method('reboot')->with(null)->willReturnCallback(static function () use (&$liveContainer, $rebootedContainer): void {
            $liveContainer = $rebootedContainer;
        });
        $kernel->method('getContainer')->willReturnCallback(static function () use (&$liveContainer): Container {
            return $liveContainer;
        });

        $exchanges = [
            new RecordingExchange($this->makeRequest(target: '/boom')),
            new RecordingExchange($this->makeRequest(target: '/after')),
        ];

        $this->createWorker($kernel, $exchanges)->start();

        self::assertSame(1, $responsesSeenAfterReboot);
    }

    /**
     * @param list<Exchange> $exchanges
     */
    private function createWorker(WorkerKernelInterface $kernel, array $exchanges): HttpWorker
    {
        return new HttpWorker(
            $kernel,
            new ScriptedDispatcher($exchanges),
            new SymfonyRequestFactory('/srv/app/public/index.php', new ScriptedDispatcher([])),
            null,
        );
    }

    /**
     * The services the worker reads from the kernel's container.
     */
    private function createContainer(
        ServicesResetterInterface $servicesResetter = new RecordingServicesResetter(),
        EventDispatcher           $eventDispatcher = new EventDispatcher(),
    ): Container
    {
        $container = new Container();
        $container->set('event_dispatcher', $eventDispatcher);
        $container->set('services_resetter', $servicesResetter);

        return $container;
    }
}
