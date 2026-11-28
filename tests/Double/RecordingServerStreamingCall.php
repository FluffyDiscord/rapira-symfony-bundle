<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Exception\WorkDiscardedException;
use Rapira\Grpc\ServerStreamingCall;

/**
 * Drains the generator like the host: one message per yielded string, headers committed at the
 * first yield, finalized when the generator runs to its end. A throwable escaping the generator
 * leaves the call open for fail(). From yield number $discardAtYield on, the client is gone: the
 * host finalizes the call and throws WorkDiscardedException into the generator at each yield
 * instead of sending its message.
 */
class RecordingServerStreamingCall extends RecordingCall implements ServerStreamingCall
{
    /** @var list<string> */
    public array $messages = [];

    public readonly RecordingResponseMetadata $responseMetadata;

    public function __construct(
        string               $method,
        string               $message,
        private readonly int $discardAtYield = PHP_INT_MAX,
    )
    {
        parent::__construct($method, $message);
        $this->responseMetadata = new RecordingResponseMetadata();
    }

    public function getResponseMetadata(): RecordingResponseMetadata
    {
        return $this->responseMetadata;
    }

    public function respond(\Generator $messages): void
    {
        $this->ensureNotFinalized();

        $yieldNumber = 0;
        while ($messages->valid()) {
            $this->responseMetadata->headersCommitted = true;

            $message = $messages->current();
            if (!\is_string($message)) {
                throw new \TypeError('a streamed gRPC message must be a string, got ' . get_debug_type($message));
            }

            $yieldNumber++;
            $isDiscarded = $yieldNumber >= $this->discardAtYield;
            if ($isDiscarded) {
                $this->finalizeUnlessFinalized();
                $messages->throw(new WorkDiscardedException('the client went away'));

                continue;
            }

            $this->messages[] = $message;
            $messages->next();
        }

        $this->finalizeUnlessFinalized();
    }

    private function finalizeUnlessFinalized(): void
    {
        $isFinalized = $this->isFinalized();
        if (!$isFinalized) {
            $this->finalize();
        }
    }
}
