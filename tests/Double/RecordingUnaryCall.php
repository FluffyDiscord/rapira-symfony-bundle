<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Grpc\UnaryCall;

class RecordingUnaryCall extends RecordingCall implements UnaryCall
{
    /** @var list<string> */
    public array $responses = [];

    public function respond(string $message): void
    {
        $this->finalize();
        $this->responses[] = $message;
    }
}
