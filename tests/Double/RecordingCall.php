<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Exception\AlreadyFinalizedError;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Grpc\Call;
use Rapira\Grpc\Call\Context;
use Rapira\Grpc\Call\Protocol;
use Rapira\Grpc\Metadata;
use Rapira\Grpc\Responder;
use Rapira\Grpc\Responder\ResponseMetadata;
use Rapira\Grpc\Status;
use Rapira\InetAddress;

/**
 * The context, the fail() verb and the response-stream drain every recording call kind shares; the
 * request side lives in RecordingUnaryRequestCall and RecordingStreamingRequestCall. Finalizing twice
 * throws, as the host does, so a worker that answers a call twice fails the test.
 */
abstract class RecordingCall implements Call, Responder
{
    /** @var list<Status> */
    public array $failures = [];

    private bool $finalized = false;

    public function __construct(
        private readonly string $method,
    )
    {
    }

    public function getContext(): Context
    {
        return new Context(
            method: $this->method,
            metadata: new Metadata(),
            deadline: null,
            remote: new InetAddress('203.0.113.7', 44321),
            tls: null,
            protocol: Protocol::Grpc,
            receivedAt: 1_788_000_000.5,
        );
    }

    public function getResponseMetadata(): ResponseMetadata
    {
        throw new \LogicException('the worker never touches response metadata');
    }

    public function fail(Status $status): void
    {
        $this->finalize();
        $this->failures[] = $status;
    }

    public function isFinalized(): bool
    {
        return $this->finalized;
    }

    public function isCancelled(): bool
    {
        return false;
    }

    protected function ensureNotFinalized(): void
    {
        if ($this->finalized) {
            throw new AlreadyFinalizedError('the call was already finalized');
        }
    }

    protected function finalize(): void
    {
        $this->ensureNotFinalized();
        $this->finalized = true;
    }

    /**
     * Drains a response stream like the host: $send gets each yielded string, and the call is
     * finalized when the generator runs to its end, unless the host already finalized it. A throwable
     * escaping the generator leaves the call as it is. From yield number $discardAtYield on, the
     * client is gone: the host finalizes the call and throws WorkDiscardedException into the
     * generator at each yield instead of sending its message.
     *
     * @param \Closure(string): void $send
     */
    protected function drain(\Generator $messages, \Closure $send, int $discardAtYield = PHP_INT_MAX): void
    {
        $this->ensureNotFinalized();

        $yieldNumber = 0;
        while ($messages->valid()) {
            $message = $messages->current();
            $isString = \is_string($message);
            if (!$isString) {
                throw new \TypeError('a streamed gRPC message must be a string, got ' . get_debug_type($message));
            }

            $yieldNumber++;
            $isDiscarded = $yieldNumber >= $discardAtYield;
            if ($isDiscarded) {
                $this->finalizeUnlessFinalized();
                $messages->throw(new WorkDiscardedException('the client went away'));

                continue;
            }

            $send($message);
            $messages->next();
        }

        $this->finalizeUnlessFinalized();
    }

    private function finalizeUnlessFinalized(): void
    {
        if (!$this->finalized) {
            $this->finalize();
        }
    }
}
