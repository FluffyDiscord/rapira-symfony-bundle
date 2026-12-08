<?php

namespace FluffyDiscord\RapiraBundle\Worker;

use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\ClientStreamingCall;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\ServiceInfo;
use Rapira\Grpc\UnaryCall;

interface GrpcDispatcherInterface
{
    /**
     * @return UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall|null Null when no more work will come for this app instance.
     */
    public function receive(): UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall|null;

    /**
     * @return list<ServiceInfo>
     */
    public function getServices(): array;
}
