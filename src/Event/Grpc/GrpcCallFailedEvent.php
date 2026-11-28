<?php

namespace FluffyDiscord\RapiraBundle\Event\Grpc;

use Rapira\Grpc\Call;
use Symfony\Contracts\EventDispatcher\Event;

class GrpcCallFailedEvent extends Event
{
    public function __construct(
        public readonly Call       $call,
        public readonly \Throwable $throwable,
    )
    {
    }
}
