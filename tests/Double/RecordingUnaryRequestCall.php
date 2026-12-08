<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Grpc\UnaryRequest;

/**
 * The one request message of unary and server-streaming calls, in hand before dispatch.
 */
abstract class RecordingUnaryRequestCall extends RecordingCall implements UnaryRequest
{
    public function __construct(
        string                  $method,
        private readonly string $message,
    )
    {
        parent::__construct($method);
    }

    public function getMessage(): string
    {
        return $this->message;
    }
}
