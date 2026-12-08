<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Grpc\Exception\HeadersAlreadyCommittedError;
use Rapira\Grpc\Metadata;
use Rapira\Grpc\Responder\ResponseMetadata;

/**
 * Accepts headers until the streaming double commits them with the first message sent, then throws
 * HeadersAlreadyCommittedError as the host does. Trailers stay open.
 */
class RecordingResponseMetadata implements ResponseMetadata
{
    public bool $headersCommitted = false;

    /** @var array<lowercase-string&non-empty-string, list<string>> */
    private array $headers = [];

    /** @var array<lowercase-string&non-empty-string, list<string>> */
    private array $trailers = [];

    public function addHeader(string $name, string $value): void
    {
        $this->ensureHeadersOpen();
        $this->headers[strtolower($name)][] = $value;
    }

    public function addBinaryHeader(string $name, string $bytes): void
    {
        $this->ensureHeadersOpen();
        $this->headers[strtolower($name)][] = $bytes;
    }

    public function addTrailer(string $name, string $value): void
    {
        $this->trailers[strtolower($name)][] = $value;
    }

    public function addBinaryTrailer(string $name, string $bytes): void
    {
        $this->trailers[strtolower($name)][] = $bytes;
    }

    public function headers(): Metadata
    {
        return new Metadata($this->headers);
    }

    public function trailers(): Metadata
    {
        return new Metadata($this->trailers);
    }

    private function ensureHeadersOpen(): void
    {
        if ($this->headersCommitted) {
            throw new HeadersAlreadyCommittedError('the response headers already left at the first yield');
        }
    }
}
