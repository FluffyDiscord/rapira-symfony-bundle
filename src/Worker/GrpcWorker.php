<?php

namespace FluffyDiscord\RapiraBundle\Worker;

use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallFailedEvent;
use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallReceivedEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerBootingEvent;
use FluffyDiscord\RapiraBundle\Grpc\GrpcHandler;
use Google\Protobuf\Internal\Message;
use Psr\Container\ContainerInterface;
use Rapira\Exception\RapiraThrowable;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\Call\MessageStream;
use Rapira\Grpc\ClientStreamingCall;
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\MethodKind;
use Rapira\Grpc\Responder;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\Status;
use Rapira\Grpc\StatusCode;
use Rapira\Grpc\StreamingRequest;
use Rapira\Grpc\StreamingResponder;
use Rapira\Grpc\UnaryCall;
use Rapira\Http\Exchange;
use Rapira\LogLevel;
use Sentry\State\HubInterface as SentryHubInterface;
use Symfony\Component\HttpKernel\KernelInterface;

class GrpcWorker extends AbstractWorker
{
    public function __construct(
        KernelInterface                          $kernel,
        private readonly GrpcDispatcherInterface $dispatcher,
        ?SentryHubInterface                      $sentryHub,
    )
    {
        parent::__construct($kernel, $sentryHub);
    }

    public function start(): void
    {
        $this->log('rapira grpc worker started');

        $this->kernel->boot();

        $this->getEventDispatcher()->dispatch(new WorkerBootingEvent());
        $this->warnAboutMethodsWithoutHandler();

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

    public function serveOnce(Exchange|UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall $unit): void
    {
        assert(!$unit instanceof Exchange);

        $this->kernel->boot();
        $this->getEventDispatcher()->dispatch(new WorkerBootingEvent());

        $this->handleCall($unit);
    }

    private function handleCall(UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall $call): void
    {
        $failed = false;
        $isCallReceived = false;

        try {
            $this->beginUnitOfWork();

            $isCallReceived = true;
            $this->getEventDispatcher()->dispatch(new GrpcCallReceivedEvent($call));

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
                $this->getEventDispatcher()->dispatch(new GrpcCallFailedEvent($call, $throwable));
            }

            $this->sentryHub?->captureException($throwable);
            $this->log((string) $throwable);

            $isDebug = $this->kernel->isDebug();
            $message = $isDebug ? $throwable->getMessage() : 'internal error';
            $this->failCall($call, new Status(StatusCode::Internal, $message));

            $failed = true;
        } finally {
            $this->dropStrayOutput();
            $this->finishUnitOfWork(null);
            $this->endUnitOfWork($failed);
        }
    }

    private function answerCall(UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall $call): void
    {
        $replies = $this->invokeHandler($call);

        if ($call instanceof StreamingResponder) {
            $this->respondWithStream($call, $replies);

            return;
        }

        $call->respond($this->serializeReply($replies));
    }

    private function respondWithStream(StreamingResponder $call, mixed $replies): void
    {
        if (!$replies instanceof \Generator) {
            throw new \LogicException(sprintf('gRPC handlers of methods with a response stream must return a Generator, got "%s".', get_debug_type($replies)));
        }

        $call->respond($this->serializeEachReply($replies));
    }

    private function invokeHandler(UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall $call): mixed
    {
        $method = $call->getContext()->method;

        $handler = $this->findHandler($method);
        if ($handler === null) {
            throw new GrpcException(StatusCode::Unimplemented, sprintf('%s is not implemented', $method));
        }

        $isStreamingRequest = $call instanceof StreamingRequest;
        if ($isStreamingRequest !== $handler->takesRequestStream) {
            throw new GrpcException(StatusCode::Unimplemented, $this->describeRequestShapeMismatch($method, $isStreamingRequest));
        }

        $request = $call instanceof StreamingRequest
            ? $this->decodeEachRequest($handler, $call->getMessages())
            : $this->decodeRequest($handler, $call->getMessage());
        $arguments = $handler->takesCall ? [$request, $call] : [$request];

        return ($handler->method)(...$arguments);
    }

    /**
     * @return \Generator<int, Message>
     */
    private function decodeEachRequest(GrpcHandler $handler, MessageStream $messages): \Generator
    {
        foreach ($messages as $message) {
            yield $this->decodeRequest($handler, $message);
        }
    }

    private function decodeRequest(GrpcHandler $handler, string $message): Message
    {
        // @mago-ignore analysis:unsafe-instantiation
        // @invariant protoc generates every message class with the same `__construct($data = NULL)`.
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
            throw new \LogicException(sprintf('gRPC handlers must return or yield "%s" objects, got "%s".', Message::class, get_debug_type($reply)));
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

    private function findHandler(string $fullMethod): ?GrpcHandler
    {
        $handlers = $this->kernel->getContainer()->get(GrpcHandler::LOCATOR_ID);
        assert($handlers instanceof ContainerInterface);

        $handlerKey = strtolower($fullMethod);
        $hasHandler = $handlers->has($handlerKey);
        if (!$hasHandler) {
            return null;
        }

        $handler = $handlers->get($handlerKey);
        assert($handler instanceof GrpcHandler);

        return $handler;
    }

    private function warnAboutMethodsWithoutHandler(): void
    {
        foreach ($this->dispatcher->getServices() as $service) {
            foreach ($service->methods as $method) {
                $this->warnAboutUnusableHandler($service->name . '/' . $method->name, $method->kind);
            }
        }
    }

    private function warnAboutUnusableHandler(string $fullMethod, MethodKind $kind): void
    {
        $handler = $this->findHandler($fullMethod);
        if ($handler === null) {
            $this->log(sprintf('gRPC method %s has no handler, its calls fail with UNIMPLEMENTED', $fullMethod), LogLevel::Warning);

            return;
        }

        $isStreamingRequest = $kind->isStreamingRequest();
        if ($isStreamingRequest !== $handler->takesRequestStream) {
            $this->log($this->describeRequestShapeMismatch($fullMethod, $isStreamingRequest) . ', its calls fail with UNIMPLEMENTED', LogLevel::Warning);
        }
    }

    private function describeRequestShapeMismatch(string $fullMethod, bool $isStreamingRequest): string
    {
        $methodShape = $isStreamingRequest ? 'a stream of request messages' : 'one request message';
        $handlerShape = $isStreamingRequest ? 'one request message' : 'a stream of request messages';

        return sprintf('%s takes %s, its handler takes %s', $fullMethod, $methodShape, $handlerShape);
    }
}
