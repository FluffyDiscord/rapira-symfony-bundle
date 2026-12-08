<?php

namespace FluffyDiscord\RapiraBundle\Profiling;

use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallReceivedEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerRequestReceivedEvent;
use Rapira\LogLevel;

class LeakReporter
{
    private const int MAX_REPORTED_CLASSES = 20;

    private int $requestCount = 0;

    /** @var array<class-string, int>|null */
    private ?array $previousCounts = null;

    /** @var array<class-string, int> */
    private array $previousGrowth = [];

    public function __construct(
        private readonly int $everyRequests,
    )
    {
    }

    public function __invoke(WorkerRequestReceivedEvent|GrpcCallReceivedEvent $event): void
    {
        $this->requestCount++;
        $isSnapshotDue = $this->requestCount % $this->everyRequests === 0;
        if (!$isSnapshotDue) {
            return;
        }

        gc_collect_cycles();
        $counts = \Rapira\count_objects();

        $growth = $this->previousCounts === null ? [] : $this->getGrowth($this->previousCounts, $counts);
        $leaks = array_intersect_key($growth, $this->previousGrowth);
        $this->previousCounts = $counts;
        $this->previousGrowth = $growth;

        if ($leaks === []) {
            return;
        }

        $this->report($leaks);
    }

    /**
     * @param array<class-string, int> $previousCounts
     * @param array<class-string, int> $counts
     *
     * @return array<class-string, int>
     */
    private function getGrowth(array $previousCounts, array $counts): array
    {
        $growth = [];
        foreach ($counts as $class => $count) {
            $delta = $count - ($previousCounts[$class] ?? 0);
            if ($delta > 0) {
                $growth[$class] = $delta;
            }
        }

        return $growth;
    }

    /**
     * @param array<class-string, int> $leaks
     */
    private function report(array $leaks): void
    {
        arsort($leaks);
        $topLeaks = array_slice($leaks, offset: 0, length: self::MAX_REPORTED_CLASSES, preserve_keys: true);

        $entries = [];
        foreach ($topLeaks as $class => $delta) {
            $entries[] = sprintf('%s +%d', $class, $delta);
        }

        $message = sprintf(
            '[rapira-symfony] live objects grew in two consecutive intervals of %d requests: %s',
            $this->everyRequests,
            implode(', ', $entries),
        );
        \Rapira\log($message, LogLevel::Warning);
    }
}
