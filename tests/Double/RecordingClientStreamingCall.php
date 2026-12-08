<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Grpc\ClientStreamingCall;

class RecordingClientStreamingCall extends RecordingStreamingRequestCall implements ClientStreamingCall
{
    /** @var list<string> */
    public array $responses = [];

    public function respond(string $message): void
    {
        $this->finalize();
        $this->responses[] = $message;
    }
}
