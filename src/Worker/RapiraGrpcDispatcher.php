<?php

namespace FluffyDiscord\RapiraBundle\Worker;

use Rapira\Exception\ClosedException;
use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\ClientStreamingCall;
use Rapira\Grpc\GrpcDispatcher;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\UnaryCall;

readonly class RapiraGrpcDispatcher implements GrpcDispatcherInterface
{
    private GrpcDispatcher $dispatcher;

    public function __construct()
    {
        $dispatcher = \Rapira\get_dispatcher();
        assert($dispatcher instanceof GrpcDispatcher);
        $this->dispatcher = $dispatcher;
    }

    public function receive(): UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall|null
    {
        try {
            return $this->dispatcher->receive();
        } catch (ClosedException) {
            return null;
        }
    }

    public function getServices(): array
    {
        return $this->dispatcher->getServices();
    }
}
