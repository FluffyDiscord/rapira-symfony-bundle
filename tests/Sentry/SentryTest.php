<?php

namespace FluffyDiscord\RapiraBundle\Tests\Sentry;

use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\SentryPass;
use FluffyDiscord\RapiraBundle\Factory\SymfonyRequestFactory;
use FluffyDiscord\RapiraBundle\Sentry\ContextSentry;
use FluffyDiscord\RapiraBundle\Sentry\HubSentry;
use FluffyDiscord\RapiraBundle\Sentry\SentryInterface;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingExchange;
use FluffyDiscord\RapiraBundle\Tests\Double\RecordingServicesResetter;
use FluffyDiscord\RapiraBundle\Tests\Double\ScriptedDispatcher;
use FluffyDiscord\RapiraBundle\Tests\Double\WorkerKernelInterface;
use FluffyDiscord\RapiraBundle\Tests\RapiraTestCase;
use FluffyDiscord\RapiraBundle\Worker\HttpWorker;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\SentryBundle\Sentry;
use Sentry\State\HubAdapter;
use Sentry\State\HubInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * Runs with the real SDK: sentry/sentry-symfony 5 has hubs, version 6 has contexts.
 */
class SentryTest extends RapiraTestCase
{
    /** @var list<Event> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        \Sentry\init([
            'dsn' => 'https://public@example.com/1',
            'default_integrations' => false,
            'before_send' => function (Event $event): ?Event {
                $this->events[] = $event;

                return null;
            },
        ]);
    }

    protected function tearDown(): void
    {
        \Sentry\init(['default_integrations' => false]);

        parent::tearDown();
    }

    public function testEachFailedRequestIsReportedWithItsOwnData(): void
    {
        $container = new Container();
        $container->set('event_dispatcher', new EventDispatcher());
        $container->set('services_resetter', new RecordingServicesResetter());

        $kernel = $this->createStub(WorkerKernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $kernel->method('handle')->willReturnCallback(static function (Request $request): never {
            \Sentry\addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'test', 'at ' . $request->getPathInfo()));

            throw new \RuntimeException('failed ' . $request->getPathInfo());
        });

        $exchanges = [
            new RecordingExchange($this->makeRequest(target: '/a')),
            new RecordingExchange($this->makeRequest(target: '/b')),
        ];
        $requestFactory = new SymfonyRequestFactory('/srv/app/public/index.php', new ScriptedDispatcher([]));

        new HttpWorker($kernel, new ScriptedDispatcher($exchanges), $requestFactory, $this->createSentry())->start();

        $reports = array_map(static fn (Event $event): array => [
            $event->getExceptions()[0]->getValue(),
            array_map(static fn (Breadcrumb $breadcrumb): ?string => $breadcrumb->getMessage(), $event->getBreadcrumbs()),
        ], $this->events);

        self::assertSame([
            ['failed /a', ['at /a']],
            ['failed /b', ['at /b']],
        ], $reports);
    }

    public function testPassPicksTheInstalledVersion(): void
    {
        foreach ([Sentry::class => ContextSentry::class, HubInterface::class => HubSentry::class] as $id => $expectedClass) {
            $container = new ContainerBuilder();
            $container->register($id);
            new SentryPass()->process($container);

            self::assertSame($expectedClass, $container->getDefinition(SentryInterface::class)->getClass());
        }

        $container = new ContainerBuilder();
        new SentryPass()->process($container);

        self::assertFalse($container->has(SentryInterface::class));
    }

    private function createSentry(): SentryInterface
    {
        return class_exists(Sentry::class) ? new ContextSentry(new Sentry()) : new HubSentry(HubAdapter::getInstance());
    }
}
