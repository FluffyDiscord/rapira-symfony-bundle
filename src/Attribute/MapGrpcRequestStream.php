<?php

namespace FluffyDiscord\RapiraBundle\Attribute;

#[\Attribute(\Attribute::TARGET_PARAMETER)]
readonly class MapGrpcRequestStream
{
    /**
     * @param class-string $messageClass
     */
    public function __construct(
        public string $messageClass,
    )
    {
    }
}
