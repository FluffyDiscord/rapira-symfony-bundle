<?php

namespace FluffyDiscord\RapiraBundle\Event\Grpc;

use Rapira\Grpc\Call;
use Symfony\Contracts\EventDispatcher\Event;

class GrpcCallReceivedEvent extends Event
{
    public function __construct(
        public readonly Call $call,
    )
    {
    }
}
