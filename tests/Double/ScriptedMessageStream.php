<?php

namespace FluffyDiscord\RapiraBundle\Tests\Double;

use Rapira\Exception\ClosedException;
use Rapira\Exception\TimeoutException;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Grpc\Call\MessageStream;

/**
 * The client already sent every scripted message and half-closed, so a pull never waits: it takes
 * the next message, or throws ClosedException once they run out. Each pull that takes a message
 * appends "pull <number>" to the shared log. From pull number $discardAtPull on, the host has
 * closed the call: the pull runs $onDiscard (the call's finalize) and throws WorkDiscardedException.
 */
class ScriptedMessageStream implements MessageStream
{
    private int $pullCount = 0;

    /**
     * @param list<string>               $messages
     * @param \ArrayObject<int, string>  $log
     */
    public function __construct(
        private array                 $messages,
        private readonly \ArrayObject $log,
        private readonly \Closure     $onDiscard,
        private readonly int          $discardAtPull = PHP_INT_MAX,
    )
    {
    }

    public function next(int $timeout = -1): string
    {
        $this->pullCount++;

        $isDiscarded = $this->pullCount >= $this->discardAtPull;
        if ($isDiscarded) {
            ($this->onDiscard)();

            throw new WorkDiscardedException('the client went away');
        }

        $message = array_shift($this->messages);
        if ($message === null) {
            throw new ClosedException('the client half-closed');
        }

        $this->log[] = 'pull ' . $this->pullCount;

        return $message;
    }

    public function tryNext(): ?string
    {
        try {
            return $this->next(0);
        } catch (TimeoutException) {
            return null;
        }
    }

    public function getIterator(): \Generator
    {
        while (true) {
            try {
                $message = $this->next();
            } catch (ClosedException) {
                return;
            }

            yield $message;
        }
    }
}
