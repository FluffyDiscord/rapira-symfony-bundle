<?php

namespace App\Grpc;

use App\AppInstance;
use App\Grpc\Message\EchoReply;
use App\Grpc\Message\EchoRequest;
use FluffyDiscord\RapiraBundle\Attribute\AsGrpcService;
use FluffyDiscord\RapiraBundle\Attribute\MapGrpcRequestStream;
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\StatusCode;

#[AsGrpcService('echo.v1.EchoService')]
class EchoService
{
    private const int REPLIES_BEFORE_ABORT = 2;

    public function echo(EchoRequest $request): EchoReply
    {
        return $this->reply($request->getText());
    }

    public function count(EchoRequest $request): \Generator
    {
        for ($number = 1; $number <= $request->getCount(); $number++) {
            yield $this->reply((string) $number);
        }
    }

    public function fail(EchoRequest $request): EchoReply
    {
        throw new GrpcException(StatusCode::NotFound, 'no echo for ' . $request->getText());
    }

    public function crash(EchoRequest $request): EchoReply
    {
        throw new \RuntimeException('echo handler blew up for ' . $request->getText());
    }

    public function countThenFail(EchoRequest $request): \Generator
    {
        for ($number = 1; $number <= self::REPLIES_BEFORE_ABORT; $number++) {
            yield $this->reply((string) $number);
        }

        throw new GrpcException(StatusCode::Aborted, 'aborted after ' . self::REPLIES_BEFORE_ABORT . ' replies for ' . $request->getText());
    }

    /**
     * @param iterable<EchoRequest> $requests
     */
    public function collect(#[MapGrpcRequestStream(EchoRequest::class)] iterable $requests): EchoReply
    {
        $texts = [];
        foreach ($requests as $request) {
            $texts[] = $request->getText();
        }

        return $this->reply(implode(' ', $texts));
    }

    private function reply(string $text): EchoReply
    {
        return new EchoReply(['text' => $text, 'instance' => AppInstance::getId()]);
    }
}
