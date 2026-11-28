<?php

namespace FluffyDiscord\RapiraBundle\Grpc;

use Google\Protobuf\Internal\Message;

readonly class GrpcHandler
{
    /**
     * @param class-string<Message> $requestClass
     */
    public function __construct(
        public \Closure $method,
        public string   $requestClass,
        public bool     $takesCall,
    )
    {
    }
}
