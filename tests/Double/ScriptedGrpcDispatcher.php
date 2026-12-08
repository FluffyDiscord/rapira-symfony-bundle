<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use FluffyDiscord\RapiraBundle\Worker\GrpcDispatcherInterface;
use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\ClientStreamingCall;
use Rapira\Grpc\Responder;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\ServiceInfo;
use Rapira\Grpc\UnaryCall;

/**
 * Like the host, it cannot fail a call that is still referenced: receive() throws when the previous
 * call is alive and unfinalized, because the real host would wait for it forever.
 */
class ScriptedGrpcDispatcher implements GrpcDispatcherInterface
{
    /** @var \WeakReference<Responder>|null */
    private ?\WeakReference $previousCall = null;

    /**
     * @param list<UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall> $calls served in order; the loop ends when they run out
     * @param list<ServiceInfo>                                                         $services
     */
    public function __construct(
        private array          $calls,
        private readonly array $services = [],
    )
    {
    }

    public function receive(): UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall|null
    {
        $previousCall = $this->previousCall?->get();
        $isPreviousCallLeftOpen = $previousCall instanceof Responder && !$previousCall->isFinalized();
        if ($isPreviousCallLeftOpen) {
            throw new \Error('the previous call is still referenced and was never finalized');
        }

        $call = array_shift($this->calls);
        $this->previousCall = $call === null ? null : \WeakReference::create($call);

        return $call;
    }

    public function getServices(): array
    {
        return $this->services;
    }
}
