<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Grpc\StreamingRequest;

/**
 * The request messages of client-streaming and bidi calls, pulled from a ScriptedMessageStream that
 * finalizes this call when the host discards it.
 */
abstract class RecordingStreamingRequestCall extends RecordingCall implements StreamingRequest
{
    /** @var \ArrayObject<int, string> */
    public readonly \ArrayObject $log;

    private readonly ScriptedMessageStream $requestMessages;

    /**
     * @param list<string>                   $messages
     * @param \ArrayObject<int, string>|null $log      shared with the response side to record the order of pulls and sends
     */
    public function __construct(
        string        $method,
        array         $messages,
        ?\ArrayObject $log = null,
        int           $discardAtPull = PHP_INT_MAX,
    )
    {
        parent::__construct($method);
        $this->log = $log ?? new \ArrayObject();
        $this->requestMessages = new ScriptedMessageStream($messages, $this->log, $this->finalize(...), $discardAtPull);
    }

    public function getMessages(): ScriptedMessageStream
    {
        return $this->requestMessages;
    }
}
