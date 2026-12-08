<?php

namespace FluffyDiscord\RapiraBundle\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
readonly class AsGrpcService
{
    public function __construct(
        public string $name,
    )
    {
    }
}
