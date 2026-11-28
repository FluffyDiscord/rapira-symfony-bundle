<?php

namespace FluffyDiscord\RapiraBundle\Tests\Worker;

use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallFailedEvent;
use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallReceivedEvent;
use FluffyDiscord\RapiraBundle\Grpc\GrpcServiceRegistry;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingServerStreamingCall;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingServicesResetter;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingUnaryCall;
use FluffyDiscord\RapiraBundle\Tests\Double\ScriptedGrpcDispatcher;
use FluffyDiscord\RapiraBundle\Tests\Double\WorkerKernelInterface;
use FluffyDiscord\RapiraBundle\Tests\Fixture\EchoReply;
use FluffyDiscord\RapiraBundle\Tests\Fixture\EchoRequest;
use FluffyDiscord\RapiraBundle\Tests\Fixture\EchoService;
use FluffyDiscord\RapiraBundle\Worker\GrpcWorker;
use PHPUnit\Framework\TestCase;
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\StatusCode;
use Rapira\Grpc\UnaryCall;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

class GrpcWorkerTest extends TestCase
{
    /**
     * @param list<UnaryCall|ServerStreamingCall> $calls
     */
    private function createWorker(
        WorkerKernelInterface      $kernel,
        array                      $calls,
        EchoService                $service = new EchoService(),
        EventDispatcher            $eventDispatcher = new EventDispatcher(),
        ?ServicesResetterInterface $servicesResetter = null,
    ): GrpcWorker
    {
        return new GrpcWorker(
            $kernel,
            $eventDispatcher,
            false,
            new ScriptedGrpcDispatcher($calls),
            $this->createServiceRegistry($service),
            $servicesResetter ?? new RecordingServicesResetter(),
            null,
        );
    }

    private function createServiceRegistry(EchoService $service): GrpcServiceRegistry
    {
        $services = new Container();
        $services->set('echo.v1.EchoService', $service);

        return new GrpcServiceRegistry($services);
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

    public function testUnaryReplyIsSerializedIntoRespond(): void
    {
        $call = $this->createUnaryCall('Echo');

        $kernel = $this->createMock(WorkerKernelInterface::class);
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
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call])->start();

        self::assertSame(['tick 1', 'tick 2', 'tick 3'], array_map($this->decodeReplyText(...), $call->messages));
        self::assertTrue($call->isFinalized());
        self::assertSame([], $call->failures);
    }

    public function testDiscardedStreamIsThrownIntoTheHandlersGenerator(): void
    {
        $service = new EchoService();
        $call = $this->createStreamingCall('Count', 3, discardAtYield: 2);

        $this->createWorker($this->createStub(WorkerKernelInterface::class), [$call], $service)->start();

        self::assertSame(['tick 1'], array_map($this->decodeReplyText(...), $call->messages));
        self::assertSame(2, $service->discardedAtNumber, 'the handler catches the discard at its own yield');
        self::assertSame([], $call->failures);
    }

    public function testDiscardTheHandlerDoesNotCatchEndsTheCallWithoutACrash(): void
    {
        $call = $this->createStreamingCall('CountWithLateHeader', 2, discardAtYield: 1);

        $failedEvents = 0;
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(GrpcCallFailedEvent::class, static function () use (&$failedEvents): void {
            $failedEvents++;
        });

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call], eventDispatcher: $eventDispatcher)->start();

        self::assertSame([], $call->messages);
        self::assertSame([], $call->failures);
        self::assertSame(0, $failedEvents, 'the host closed the call, so the escaping discard is no crash');
    }

    public function testContractMisuseInAnOpenCallIsACrash(): void
    {
        $call = $this->createStreamingCall('CountWithLateHeader', 2);

        $failedEvents = 0;
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(GrpcCallFailedEvent::class, static function () use (&$failedEvents): void {
            $failedEvents++;
        });

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->expects(self::once())->method('reboot');

        $this->createWorker($kernel, [$call], eventDispatcher: $eventDispatcher)->start();

        self::assertSame(['tick 1'], array_map($this->decodeReplyText(...), $call->messages));
        self::assertCount(1, $call->failures, 'a header after the first yield leaves the call open, so the worker must fail it');
        self::assertSame(StatusCode::Internal, $call->failures[0]->code);
        self::assertSame(1, $failedEvents);
    }

    public function testUndecodableRequestFailsWithInvalidArgumentWithoutRebooting(): void
    {
        $call = new RecordingUnaryCall('echo.v1.EchoService/Echo', "\x0a\x05ab");

        $failedEvents = 0;
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(GrpcCallFailedEvent::class, static function () use (&$failedEvents): void {
            $failedEvents++;
        });

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call], eventDispatcher: $eventDispatcher)->start();

        self::assertSame(StatusCode::InvalidArgument, $call->failures[0]->code);
        self::assertSame(0, $failedEvents);
    }

    public function testGrpcExceptionFailsWithItsStatusWithoutRebooting(): void
    {
        $call = $this->createUnaryCall('Fail');

        $failedEvents = 0;
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(GrpcCallFailedEvent::class, static function () use (&$failedEvents): void {
            $failedEvents++;
        });

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call], eventDispatcher: $eventDispatcher)->start();

        self::assertSame(StatusCode::NotFound, $call->failures[0]->code);
        self::assertSame('no echo for hello', $call->failures[0]->message);
        self::assertSame(0, $failedEvents);
    }

    public function testCrashFailsWithInternalAndRebootsOntoTheNewContainersServices(): void
    {
        $bootService = new EchoService();
        $rebootedService = new EchoService();

        $rebootedContainer = new Container();
        $rebootedContainer->set(GrpcServiceRegistry::class, $this->createServiceRegistry($rebootedService));

        $liveContainer = new Container();

        $failures = [];
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(GrpcCallFailedEvent::class, static function (GrpcCallFailedEvent $event) use (&$failures): void {
            $failures[] = $event->throwable->getMessage();
        });

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->expects(self::once())->method('reboot')->willReturnCallback(static function () use (&$liveContainer, $rebootedContainer): void {
            $liveContainer = $rebootedContainer;
        });
        $kernel->method('getContainer')->willReturnCallback(static function () use (&$liveContainer): Container {
            return $liveContainer;
        });

        $crash = $this->createUnaryCall('Crash');
        $after = $this->createUnaryCall('Echo');

        $this->createWorker($kernel, [$crash, $after], $bootService, $eventDispatcher)->start();

        self::assertSame(StatusCode::Internal, $crash->failures[0]->code);
        self::assertSame('internal error', $crash->failures[0]->message);
        self::assertSame(['echo handler blew up'], $failures);
        self::assertSame(['Crash'], $bootService->handledRpcs);
        self::assertSame(['Echo'], $rebootedService->handledRpcs, 'the call after the reboot reaches the new container\'s service');
    }

    public function testUnknownMethodFailsWithUnimplemented(): void
    {
        $call = $this->createUnaryCall('Shout');
        $extraParameterCall = $this->createUnaryCall('EchoWithPrefix');

        $this->createWorker($this->createStub(WorkerKernelInterface::class), [$call, $extraParameterCall])->start();

        self::assertSame(StatusCode::Unimplemented, $call->failures[0]->code);
        self::assertSame([], $call->responses);
        self::assertSame(StatusCode::Unimplemented, $extraParameterCall->failures[0]->code, 'a method that requires a parameter the worker does not pass is no handler');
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

        $this->createWorker($this->createStub(WorkerKernelInterface::class), $calls, servicesResetter: $servicesResetter)->start();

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

        $this->expectOutputString('');

        $this->createWorker($this->createStub(WorkerKernelInterface::class), [$chatter, $after], eventDispatcher: $eventDispatcher)->start();

        self::assertSame($outputBufferLevel, ob_get_level());
        self::assertSame([$outputBufferLevel + 1, $outputBufferLevel + 1], $levelsAtReceive, 'every call starts in one fresh buffer');
        self::assertSame('hello', $this->decodeReplyText($after->responses[0]));
    }

    public function testReceivedListenerThrowingGrpcExceptionRejectsBeforeTheHandlerRuns(): void
    {
        $service = new EchoService();
        $call = $this->createUnaryCall('Echo');

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(GrpcCallReceivedEvent::class, static function (): never {
            throw new GrpcException(StatusCode::Unauthenticated, 'missing token');
        });

        $kernel = $this->createMock(WorkerKernelInterface::class);
        $kernel->expects(self::never())->method('reboot');

        $this->createWorker($kernel, [$call], $service, $eventDispatcher)->start();

        self::assertSame(StatusCode::Unauthenticated, $call->failures[0]->code);
        self::assertSame([], $service->handledRpcs);
        self::assertSame([], $call->responses);
    }
}
