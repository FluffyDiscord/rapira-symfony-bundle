<?php

namespace FluffyDiscord\RapiraBundle\Tests\Worker;

use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallFailedEvent;
use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallReceivedEvent;
use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\GrpcHandlerPass;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingBidiStreamingCall;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingClientStreamingCall;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingServerStreamingCall;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingServicesResetter;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingUnaryCall;
use FluffyDiscord\RapiraBundle\Tests\Double\ScriptedGrpcDispatcher;
use FluffyDiscord\RapiraBundle\Tests\Double\WorkerKernelInterface;
use FluffyDiscord\RapiraBundle\Tests\Fixture\EchoReply;
use FluffyDiscord\RapiraBundle\Tests\Fixture\EchoRequest;
use FluffyDiscord\RapiraBundle\Tests\Fixture\EchoService;
use FluffyDiscord\RapiraBundle\Tests\Fixture\ExtraParameterEchoService;
use FluffyDiscord\RapiraBundle\Worker\GrpcWorker;
use PHPUnit\Framework\TestCase;
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\StatusCode;
use Rapira\Grpc\UnaryCall;
use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\ClientStreamingCall;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

class GrpcWorkerTest extends TestCase
{
    public function testUnaryReplyIsSerializedIntoRespond(): void
    {
        $call = $this->createUnaryCall('Echo');

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertCount(1, $call->responses);
        self::assertSame('hello', $this->decodeReplyText($call->responses[0]));
        self::assertSame([], $call->failures);
    }

    public function testStreamingRepliesAreSentOneMessageEach(): void
    {
        $call = $this->createStreamingCall('Count', 3);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(['tick 1', 'tick 2', 'tick 3'], array_map($this->decodeReplyText(...), $call->messages));
        self::assertTrue($call->isFinalized());
        self::assertSame([], $call->failures);
    }

    public function testDiscardedStreamIsThrownIntoTheHandlersGenerator(): void
    {
        $call = $this->createStreamingCall('Count', 3, discardAtYield: 2);

        $container = $this->createContainer();
        $service = $this->getEchoService($container);

        $kernel = $this->createStub(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(['tick 1'], array_map($this->decodeReplyText(...), $call->messages));
        self::assertSame(2, $service->discardedAtNumber, 'the handler catches the discard at its own yield');
        self::assertSame([], $call->failures);
    }

    public function testDiscardTheHandlerDoesNotCatchEndsTheCallWithoutACrash(): void
    {
        $call = $this->createStreamingCall('CountWithLateHeader', 2, discardAtYield: 1);

        $eventDispatcher = new EventDispatcher();
        $failedEvents = $this->recordFailedEvents($eventDispatcher);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer(eventDispatcher: $eventDispatcher));
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertSame([], $call->messages);
        self::assertSame([], $call->failures);
        self::assertCount(0, $failedEvents, 'the host closed the call, so the escaping discard is no crash');
    }

    public function testContractMisuseInAnOpenCallIsACrash(): void
    {
        $call = $this->createStreamingCall('CountWithLateHeader', 2);

        $eventDispatcher = new EventDispatcher();
        $failedEvents = $this->recordFailedEvents($eventDispatcher);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer(eventDispatcher: $eventDispatcher));
        $kernel->expects(self::once())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(['tick 1'], array_map($this->decodeReplyText(...), $call->messages));
        self::assertCount(1, $call->failures, 'a header after the first yield leaves the call open, so the worker must fail it');
        self::assertSame(StatusCode::Internal, $call->failures[0]->code);
        self::assertCount(1, $failedEvents);
    }

    public function testUndecodableRequestFailsWithInvalidArgumentWithoutRebooting(): void
    {
        $call = new RecordingUnaryCall('echo.v1.EchoService/Echo', "\x0a\x05ab");

        $eventDispatcher = new EventDispatcher();
        $failedEvents = $this->recordFailedEvents($eventDispatcher);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer(eventDispatcher: $eventDispatcher));
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(StatusCode::InvalidArgument, $call->failures[0]->code);
        self::assertCount(0, $failedEvents);
    }

    public function testGrpcExceptionFailsWithItsStatusWithoutRebooting(): void
    {
        $call = $this->createUnaryCall('Fail');

        $eventDispatcher = new EventDispatcher();
        $failedEvents = $this->recordFailedEvents($eventDispatcher);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer(eventDispatcher: $eventDispatcher));
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(StatusCode::NotFound, $call->failures[0]->code);
        self::assertSame('no echo for hello', $call->failures[0]->message);
        self::assertCount(0, $failedEvents);
    }

    public function testCrashFailsWithInternalAndRebootsOntoTheNewContainersServices(): void
    {
        $eventDispatcher = new EventDispatcher();
        $failedEvents = $this->recordFailedEvents($eventDispatcher);

        $liveContainer = $this->createContainer($eventDispatcher);
        $bootService = $this->getEchoService($liveContainer);

        $rebootedContainer = $this->createContainer();
        $rebootedService = $this->getEchoService($rebootedContainer);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->expects(self::once())->method('reboot')->willReturnCallback(static function () use (&$liveContainer, $rebootedContainer): void {
            $liveContainer = $rebootedContainer;
        });
        $kernel->method('getContainer')->willReturnCallback(static function () use (&$liveContainer): Container {
            return $liveContainer;
        });

        $crash = $this->createUnaryCall('Crash');
        $after = $this->createUnaryCall('Echo');

        $this->createWorker($kernel, [$crash, $after])->start();

        self::assertSame(StatusCode::Internal, $crash->failures[0]->code);
        self::assertSame('internal error', $crash->failures[0]->message);
        self::assertSame(['echo handler blew up'], array_map(static fn (GrpcCallFailedEvent $event): string => $event->throwable->getMessage(), $failedEvents->getArrayCopy()));
        self::assertSame(['Crash'], $bootService->handledRpcs);
        self::assertSame(['Echo'], $rebootedService->handledRpcs, 'the call after the reboot reaches the new container\'s service');
    }

    public function testUnknownMethodFailsWithUnimplemented(): void
    {
        $call = $this->createUnaryCall('Shout');

        $kernel = $this->createStub(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(StatusCode::Unimplemented, $call->failures[0]->code);
        self::assertSame([], $call->responses);
    }

    public function testHandlerRequiringAParameterTheWorkerDoesNotPassFailsTheContainerBuild(): void
    {
        $container = $this->createGrpcContainerBuilder();
        $container
            ->register(ExtraParameterEchoService::class, ExtraParameterEchoService::class)
            ->addTag(GrpcHandlerPass::SERVICE_TAG, [GrpcHandlerPass::SERVICE_NAME_ATTRIBUTE => 'echo.v1.EchoService']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ExtraParameterEchoService::echo()" requires 2 parameters');

        $container->compile();
    }

    public function testServicesAreResetAfterEveryCall(): void
    {
        $servicesResetter = new RecordingServicesResetter();
        $calls = [
            $this->createUnaryCall('Echo'),
            new RecordingServerStreamingCall('echo.v1.EchoService/Count', ''),
            $this->createUnaryCall('Fail'),
            $this->createUnaryCall('Crash'),
            $this->createUnaryCall('Shout'),
        ];

        $kernel = $this->createStub(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer(servicesResetter: $servicesResetter));

        $this->createWorker($kernel, $calls)->start();

        self::assertSame(5, $servicesResetter->resetCount);
    }

    public function testStrayOutputIsDroppedAndDoesNotLeakIntoTheNextCall(): void
    {
        $chatter = $this->createUnaryCall('Chatter');
        $after = $this->createUnaryCall('Echo');

        $outputBufferLevel = ob_get_level();
        $levelsAtReceive = [];
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(GrpcCallReceivedEvent::class, static function () use (&$levelsAtReceive): void {
            $levelsAtReceive[] = ob_get_level();
        });

        $kernel = $this->createStub(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer(eventDispatcher: $eventDispatcher));

        $this->expectOutputString('');

        $this->createWorker($kernel, [$chatter, $after])->start();

        self::assertSame($outputBufferLevel, ob_get_level());
        self::assertSame([$outputBufferLevel + 1, $outputBufferLevel + 1], $levelsAtReceive, 'every call starts in one fresh buffer');
        self::assertSame('hello', $this->decodeReplyText($after->responses[0]));
    }

    public function testReceivedListenerThrowingGrpcExceptionRejectsBeforeTheHandlerRuns(): void
    {
        $call = $this->createUnaryCall('Echo');

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(GrpcCallReceivedEvent::class, static function (): never {
            throw new GrpcException(StatusCode::Unauthenticated, 'missing token');
        });

        $container = $this->createContainer($eventDispatcher);
        $service = $this->getEchoService($container);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(StatusCode::Unauthenticated, $call->failures[0]->code);
        self::assertSame([], $service->handledRpcs);
        self::assertSame([], $call->responses);
    }

    public function testClientStreamingHandlerGetsTheDecodedMessagesInOrderAndItsReplyIsSent(): void
    {
        $call = new RecordingClientStreamingCall('echo.v1.EchoService/Collect', $this->encodeRequests('one', 'two', 'three'));

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertCount(1, $call->responses);
        self::assertSame('one two three', $this->decodeReplyText($call->responses[0]));
        self::assertSame([], $call->failures);
    }

    public function testBidiPullsEachRequestOnlyAfterTheReplyToThePreviousOneWasSent(): void
    {
        $call = new RecordingBidiStreamingCall('echo.v1.EchoService/Chat', $this->encodeRequests('hi', 'bye'));

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer());
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(['pull 1', 'send 1', 'pull 2', 'send 2'], $call->log->getArrayCopy());
        self::assertSame(['re: hi', 're: bye'], array_map($this->decodeReplyText(...), $call->messages));
        self::assertTrue($call->isFinalized());
        self::assertSame([], $call->failures);
    }

    public function testUndecodableStreamMessageFailsWithInvalidArgumentWithoutRebooting(): void
    {
        $messages = [...$this->encodeRequests('one'), "\x0a\x05ab"];
        $call = new RecordingClientStreamingCall('echo.v1.EchoService/Collect', $messages);

        $eventDispatcher = new EventDispatcher();
        $failedEvents = $this->recordFailedEvents($eventDispatcher);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($this->createContainer(eventDispatcher: $eventDispatcher));
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertCount(1, $call->failures);
        self::assertSame(StatusCode::InvalidArgument, $call->failures[0]->code);
        self::assertSame([], $call->responses);
        self::assertCount(0, $failedEvents);
    }

    public function testSingleMessageHandlerForAStreamingRequestFailsWithUnimplementedNamingTheShapes(): void
    {
        $call = new RecordingClientStreamingCall('echo.v1.EchoService/Echo', $this->encodeRequests('one'));

        $eventDispatcher = new EventDispatcher();
        $failedEvents = $this->recordFailedEvents($eventDispatcher);

        $container = $this->createContainer($eventDispatcher);
        $service = $this->getEchoService($container);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertCount(1, $call->failures);
        self::assertSame(StatusCode::Unimplemented, $call->failures[0]->code);
        self::assertSame('echo.v1.EchoService/Echo takes a stream of request messages, its handler takes one request message', $call->failures[0]->message);
        self::assertSame([], $service->handledRpcs);
        self::assertSame([], $call->log->getArrayCopy(), 'the worker pulls nothing from a call it cannot hand to the handler');
        self::assertCount(0, $failedEvents);
    }

    public function testBidiDiscardedWhileWaitingForARequestSendsNothingMoreAndRunsTheHandlersFinally(): void
    {
        $call = new RecordingBidiStreamingCall('echo.v1.EchoService/Chat', $this->encodeRequests('hi', 'bye'), discardAtPull: 2);

        $eventDispatcher = new EventDispatcher();
        $failedEvents = $this->recordFailedEvents($eventDispatcher);

        $container = $this->createContainer($eventDispatcher);
        $service = $this->getEchoService($container);

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(['pull 1', 'send 1'], $call->log->getArrayCopy());
        self::assertTrue($service->isChatClosed, 'the discard unwinds the handler through its finally');
        self::assertSame([], $call->failures);
        self::assertCount(0, $failedEvents, 'the host closed the call, so the escaping discard is no crash');
    }

    /**
     * @param list<UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall> $calls
     */
    private function createWorker(WorkerKernelInterface $kernel, array $calls): GrpcWorker
    {
        return new GrpcWorker($kernel, new ScriptedGrpcDispatcher($calls), null);
    }

    /**
     * The services the worker reads from the kernel's container: the event dispatcher, the services
     * resetter and the gRPC handler locator GrpcHandlerPass builds around the container's EchoService.
     */
    private function createContainer(
        EventDispatcher           $eventDispatcher = new EventDispatcher(),
        ServicesResetterInterface $servicesResetter = new RecordingServicesResetter(),
    ): Container
    {
        $container = $this->createGrpcContainerBuilder();
        $container
            ->register(EchoService::class, EchoService::class)
            ->setPublic(true)
            ->addTag(GrpcHandlerPass::SERVICE_TAG, [GrpcHandlerPass::SERVICE_NAME_ATTRIBUTE => 'echo.v1.EchoService']);
        $container->compile();

        $container->set('event_dispatcher', $eventDispatcher);
        $container->set('services_resetter', $servicesResetter);

        return $container;
    }

    /**
     * A container where gRPC is enabled, as config/grpc.php enables it in an app.
     */
    private function createGrpcContainerBuilder(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(GrpcWorker::class)->setSynthetic(true);
        $container->addCompilerPass(new GrpcHandlerPass());

        return $container;
    }

    private function getEchoService(Container $container): EchoService
    {
        $service = $container->get(EchoService::class);
        self::assertInstanceOf(EchoService::class, $service);

        return $service;
    }

    private function createUnaryCall(string $rpc): RecordingUnaryCall
    {
        $request = new EchoRequest(['text' => 'hello']);

        return new RecordingUnaryCall('echo.v1.EchoService/' . $rpc, $request->serializeToString());
    }

    private function createStreamingCall(string $rpc, int $count, int $discardAtYield = PHP_INT_MAX): RecordingServerStreamingCall
    {
        $request = new EchoRequest(['text' => 'tick', 'count' => $count]);

        return new RecordingServerStreamingCall('echo.v1.EchoService/' . $rpc, $request->serializeToString(), $discardAtYield);
    }

    private function decodeReplyText(string $message): string
    {
        $reply = new EchoReply();
        $reply->mergeFromString($message);

        return $reply->getText();
    }

    /**
     * @return list<string>
     */
    private function encodeRequests(string ...$texts): array
    {
        $messages = [];
        foreach ($texts as $text) {
            $request = new EchoRequest(['text' => $text]);
            $messages[] = $request->serializeToString();
        }

        return $messages;
    }

    /**
     * @return \ArrayObject<int, GrpcCallFailedEvent>
     */
    private function recordFailedEvents(EventDispatcher $eventDispatcher): \ArrayObject
    {
        $failedEvents = new \ArrayObject();
        $eventDispatcher->addListener(GrpcCallFailedEvent::class, static function (GrpcCallFailedEvent $event) use ($failedEvents): void {
            $failedEvents[] = $event;
        });

        return $failedEvents;
    }
}
