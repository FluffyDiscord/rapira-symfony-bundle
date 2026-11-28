<?php

namespace FluffyDiscord\RapiraBundle\Worker;

use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallFailedEvent;
use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallReceivedEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerBootingEvent;
use FluffyDiscord\RapiraBundle\Grpc\GrpcHandler;
use FluffyDiscord\RapiraBundle\Grpc\GrpcServiceRegistry;
use Google\Protobuf\Internal\Message;
use Rapira\Exception\RapiraThrowable;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\ClientStreamingCall;
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\Responder;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\Status;
use Rapira\Grpc\StatusCode;
use Rapira\Grpc\UnaryCall;
use Rapira\LogLevel;
use Sentry\State\HubInterface as SentryHubInterface;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;

class GrpcWorker
{
    // @mago-ignore analysis:incompatible-property-default
    use WorkerLifecycleTrait;

    public function __construct(
        private readonly KernelInterface         $kernel,
        private EventDispatcherInterface         $eventDispatcher,
        private readonly bool                    $debug,
        private readonly GrpcDispatcherInterface $dispatcher,
        private GrpcServiceRegistry              $serviceRegistry,
        private ?ServicesResetterInterface       $servicesResetter = null,
        private readonly ?SentryHubInterface     $sentryHub = null,
    )
    {
    }

    public function start(): void
    {
        $pid = getmypid();
        $this->log(sprintf('rapira grpc worker started, pid %d', $pid === false ? 0 : $pid));

        $this->kernel->boot();

        $this->eventDispatcher->dispatch(new WorkerBootingEvent());
        $this->warnAboutServicesWithoutHandler();

        while (true) {
            $call = $this->dispatcher->receive();
            if ($call === null) {
                break;
            }

            $this->handleCall($call);

            // @invariant Drop the last reference before the blocking receive(), so the host's
            // Work::__destruct can fail a call we never finalized.
            unset($call);
        }
    }

    private function handleCall(UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall $call): void
    {
        $failed = false;
        $isCallReceived = false;

        try {
            $this->beginUnitOfWork();
            $this->rebindServiceRegistry();

            $isCallReceived = true;
            $this->eventDispatcher->dispatch(new GrpcCallReceivedEvent($call));

            $this->answerCall($call);
        } catch (GrpcException $exception) {
            $this->failCall($call, $exception->status);
        } catch (\Throwable $throwable) {
            $isFinalized = $call->isFinalized();
            $isClosedByHost = $throwable instanceof RapiraThrowable && $isFinalized;
            if ($isClosedByHost) {
                $this->logClosedByHost('call', $throwable);

                return;
            }

            if ($isCallReceived) {
                $this->eventDispatcher->dispatch(new GrpcCallFailedEvent($call, $throwable));
            }

            $this->sentryHub?->captureException($throwable);
            $this->log((string) $throwable);

            $message = $this->debug ? $throwable->getMessage() : 'internal error';
            $this->failCall($call, new Status(StatusCode::Internal, $message));

            $failed = true;
        } finally {
            $this->dropStrayOutput();
            $this->finishRequestAndResetServices(null);
            $this->endUnitOfWork($failed);
        }
    }

    private function answerCall(UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall $call): void
    {
        if ($call instanceof UnaryCall) {
            $this->answerUnaryCall($call);

            return;
        }

        if ($call instanceof ServerStreamingCall) {
            $this->answerServerStreamingCall($call);

            return;
        }

        throw new GrpcException(StatusCode::Unimplemented, 'client-streaming and bidi-streaming calls are not supported');
    }

    private function answerUnaryCall(UnaryCall $call): void
    {
        $reply = $this->invokeHandler($call);
        $call->respond($this->serializeReply($reply));
    }

    private function answerServerStreamingCall(ServerStreamingCall $call): void
    {
        $replies = $this->invokeHandler($call);
        if (!$replies instanceof \Generator) {
            throw new \LogicException(sprintf('A server-streaming gRPC handler must return a Generator, got %s.', get_debug_type($replies)));
        }

        $call->respond($this->serializeEachReply($replies));
    }

    private function invokeHandler(UnaryCall|ServerStreamingCall $call): mixed
    {
        $method = $call->getContext()->method;

        $handler = $this->serviceRegistry->findHandler($method);
        if ($handler === null) {
            throw new GrpcException(StatusCode::Unimplemented, sprintf('%s is not implemented', $method));
        }

        $request = $this->decodeRequest($handler, $call->getMessage());
        $arguments = $handler->takesCall ? [$request, $call] : [$request];

        return ($handler->method)(...$arguments);
    }

    private function decodeRequest(GrpcHandler $handler, string $message): Message
    {
        // @mago-ignore analysis:unsafe-instantiation
        $request = new $handler->requestClass();

        try {
            $request->mergeFromString($message);
        } catch (\Exception) {
            throw new GrpcException(StatusCode::InvalidArgument, 'the request message does not decode');
        }

        return $request;
    }

    /**
     * @param \Generator<mixed, mixed> $replies
     *
     * @return \Generator<int, string>
     */
    private function serializeEachReply(\Generator $replies): \Generator
    {
        while ($replies->valid()) {
            try {
                yield $this->serializeReply($replies->current());
            } catch (WorkDiscardedException $exception) {
                $replies->throw($exception);

                continue;
            }

            $replies->next();
        }
    }

    private function serializeReply(mixed $reply): string
    {
        if (!$reply instanceof Message) {
            throw new \LogicException(sprintf('A gRPC handler must return or yield %s objects, got %s.', Message::class, get_debug_type($reply)));
        }

        return $reply->serializeToString();
    }

    private function failCall(Responder $call, Status $status): void
    {
        $isFinalized = $call->isFinalized();
        if ($isFinalized) {
            return;
        }

        try {
            $call->fail($status);
        } catch (RapiraThrowable $throwable) {
            $this->logClosedByHost('call', $throwable);
        }
    }

    private function rebindServiceRegistry(): void
    {
        $serviceRegistry = $this->findContainerService(GrpcServiceRegistry::class);
        if ($serviceRegistry instanceof GrpcServiceRegistry) {
            $this->serviceRegistry = $serviceRegistry;
        }
    }

    private function warnAboutServicesWithoutHandler(): void
    {
        foreach ($this->dispatcher->getServices() as $service) {
            $hasHandler = $this->serviceRegistry->hasService($service->name);
            if (!$hasHandler) {
                $this->log(sprintf('gRPC service %s has no handler, its calls fail with UNIMPLEMENTED', $service->name), LogLevel::Warning);
            }
        }
    }
}
