<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Grpc\BidiStreamingCall;

/**
 * Drains the generator with RecordingCall::drain(), each sent message appending "send <number>" to
 * the log the request stream shares. The stream's WorkDiscardedException finalizes the call before
 * it escapes the generator and respond().
 */
class RecordingBidiStreamingCall extends RecordingStreamingRequestCall implements BidiStreamingCall
{
    /** @var list<string> */
    public array $messages = [];

    public function respond(\Generator $messages): void
    {
        $this->drain($messages, $this->send(...));
    }

    private function send(string $message): void
    {
        $this->messages[] = $message;
        $this->log[] = 'send ' . \count($this->messages);
    }
}
