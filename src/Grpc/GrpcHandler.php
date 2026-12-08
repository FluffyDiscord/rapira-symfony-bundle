<?php

namespace FluffyDiscord\RapiraBundle\Grpc;

use Google\Protobuf\Internal\Message;

readonly class GrpcHandler
{
    public const string LOCATOR_ID = 'rapira.grpc_handlers';

    /**
     * @param class-string<Message> $requestClass
     */
    public function __construct(
        public \Closure $method,
        public string   $requestClass,
        public bool     $takesRequestStream,
        public bool     $takesCall,
    )
    {
    }
}
