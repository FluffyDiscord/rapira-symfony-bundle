<?php

namespace FluffyDiscord\RapiraBundle\Warmup;

readonly class TwigRuntimesWarmer implements WorkerWarmerInterface
{
    /**
     * @param iterable<object> $twigRuntimes services tagged twig.runtime
     */
    public function __construct(
        private iterable $twigRuntimes = [],
    )
    {
    }

    public function warmup(): void
    {
        // @invariant Advancing the lazy tagged iterator instantiates each runtime; that is the warm-up.
        iterator_count($this->twigRuntimes);
    }
}
