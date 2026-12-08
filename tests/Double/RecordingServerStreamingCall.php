<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Grpc\ServerStreamingCall;

/**
 * Drains the generator with RecordingCall::drain(), committing the headers with the first message
 * sent. From yield number $discardAtYield on, the client is gone.
 */
class RecordingServerStreamingCall extends RecordingUnaryRequestCall implements ServerStreamingCall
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
        $this->drain($messages, $this->send(...), $this->discardAtYield);
    }

    private function send(string $message): void
    {
        $this->responseMetadata->headersCommitted = true;
        $this->messages[] = $message;
    }
}
