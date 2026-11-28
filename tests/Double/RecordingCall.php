<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Exception\AlreadyFinalizedError;
use Rapira\Grpc\Call\Context;
use Rapira\Grpc\Call\Protocol;
use Rapira\Grpc\Metadata;
use Rapira\Grpc\Responder;
use Rapira\Grpc\Responder\ResponseMetadata;
use Rapira\Grpc\Status;
use Rapira\Grpc\UnaryRequest;
use Rapira\InetAddress;

/**
 * The request side and the fail() verb both recording call kinds share. Finalizing twice throws,
 * as the host does, so a worker that answers a call twice fails the test.
 */
abstract class RecordingCall implements UnaryRequest, Responder
{
    /** @var list<Status> */
    public array $failures = [];

    private bool $finalized = false;

    public function __construct(
        private readonly string $method,
        private readonly string $message,
    )
    {
    }

    public function getContext(): Context
    {
        return new Context(
            method: $this->method,
            metadata: new Metadata(),
            deadline: null,
            remote: new InetAddress('203.0.113.7', 44321),
            tls: null,
            protocol: Protocol::Grpc,
            receivedAt: 1_788_000_000.5,
        );
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getResponseMetadata(): ResponseMetadata
    {
        throw new \LogicException('the worker never touches response metadata');
    }

    public function fail(Status $status): void
    {
        $this->finalize();
        $this->failures[] = $status;
    }

    public function isFinalized(): bool
    {
        return $this->finalized;
    }

    public function isCancelled(): bool
    {
        return false;
    }

    protected function ensureNotFinalized(): void
    {
        if ($this->finalized) {
            throw new AlreadyFinalizedError('the call was already finalized');
        }
    }

    protected function finalize(): void
    {
        $this->ensureNotFinalized();
        $this->finalized = true;
    }
}
