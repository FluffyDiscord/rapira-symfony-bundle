<?php

namespace FluffyDiscord\RapiraBundle\Tests\Fixture;

use FluffyDiscord\RapiraBundle\Attribute\MapGrpcRequestStream;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\StatusCode;

/**
 * The handler an app writes for echo_v1.proto's echo.v1.EchoService. Records the RPCs it ran and
 * the reply number at which its stream got WorkDiscardedException, and whether Chat's finally ran.
 */
class EchoService
{
    /** @var list<string> */
    public array $handledRpcs = [];

    public ?int $discardedAtNumber = null;

    public bool $isChatClosed = false;

    public function echo(EchoRequest $request): EchoReply
    {
        $this->handledRpcs[] = 'Echo';

        return new EchoReply(['text' => $request->getText()]);
    }

    public function count(EchoRequest $request, ServerStreamingCall $call): \Generator
    {
        $this->handledRpcs[] = 'Count';

        for ($number = 1; $number <= $request->getCount(); $number++) {
            try {
                yield new EchoReply(['text' => $request->getText() . ' ' . $number]);
            } catch (WorkDiscardedException) {
                $this->discardedAtNumber = $number;

                return;
            }
        }
    }

    public function countWithLateHeader(EchoRequest $request, ServerStreamingCall $call): \Generator
    {
        $this->handledRpcs[] = 'CountWithLateHeader';

        yield new EchoReply(['text' => $request->getText() . ' 1']);

        $call->getResponseMetadata()->addHeader('x-late', 'after the first yield');

        yield new EchoReply(['text' => $request->getText() . ' 2']);
    }

    public function chatter(EchoRequest $request): EchoReply
    {
        $this->handledRpcs[] = 'Chatter';

        echo 'stray-output';
        ob_start();
        echo 'unclosed-buffer';

        return new EchoReply(['text' => $request->getText()]);
    }

    public function fail(EchoRequest $request): EchoReply
    {
        $this->handledRpcs[] = 'Fail';

        throw new GrpcException(StatusCode::NotFound, 'no echo for ' . $request->getText());
    }

    public function crash(EchoRequest $request): EchoReply
    {
        $this->handledRpcs[] = 'Crash';

        throw new \RuntimeException('echo handler blew up');
    }

    /**
     * @param iterable<EchoRequest> $requests
     */
    public function collect(#[MapGrpcRequestStream(EchoRequest::class)] iterable $requests): EchoReply
    {
        $this->handledRpcs[] = 'Collect';

        $texts = [];
        foreach ($requests as $request) {
            $texts[] = $request->getText();
        }

        return new EchoReply(['text' => implode(' ', $texts)]);
    }

    /**
     * @param iterable<EchoRequest> $requests
     */
    public function chat(#[MapGrpcRequestStream(EchoRequest::class)] iterable $requests): \Generator
    {
        $this->handledRpcs[] = 'Chat';

        try {
            foreach ($requests as $request) {
                yield new EchoReply(['text' => 're: ' . $request->getText()]);
            }
        } finally {
            $this->isChatClosed = true;
        }
    }
}
