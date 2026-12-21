<?php

namespace FluffyDiscord\RapiraBundle\DependencyInjection;

use FluffyDiscord\RapiraBundle\Attribute\AsGrpcService;
use FluffyDiscord\RapiraBundle\DependencyInjection\Compiler\GrpcHandlerPass;
use FluffyDiscord\RapiraBundle\Doctrine\DoctrinePreconnectListener;
use FluffyDiscord\RapiraBundle\Doctrine\OpenTransactionListener;
use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallReceivedEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerBootingEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerRequestFailedEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerRequestFinishedEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerRequestReceivedEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerResponseSentEvent;
use FluffyDiscord\RapiraBundle\Profiling\LeakReporter;
use FluffyDiscord\RapiraBundle\Profiling\XhprofRequestProfiler;
use FluffyDiscord\RapiraBundle\Session\ReconnectingSessionHandlerFactory;
use FluffyDiscord\RapiraBundle\Vips\VipsCacheLimiter;
use FluffyDiscord\RapiraBundle\Warmup\ContainerPreloadWarmer;
use FluffyDiscord\RapiraBundle\Warmup\DoctrineWarmer;
use FluffyDiscord\RapiraBundle\Warmup\EventListenersWarmer;
use FluffyDiscord\RapiraBundle\Warmup\FormRegistryWarmer;
use FluffyDiscord\RapiraBundle\Warmup\LearnedManifestWarmer;
use FluffyDiscord\RapiraBundle\Warmup\RouterWarmer;
use FluffyDiscord\RapiraBundle\Warmup\TwigRuntimesWarmer;
use FluffyDiscord\RapiraBundle\Warmup\WarmupManifestRecorder;
use FluffyDiscord\RapiraBundle\Warmup\WarmupManifestStorage;
use FluffyDiscord\RapiraBundle\Warmup\WorkerWarmerInterface;
use FluffyDiscord\RapiraBundle\Warmup\WorkerWarmupRunner;
use Google\Protobuf\Internal\Message;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

class FluffyDiscordRapiraExtension extends Extension
{
    private const string WORKER_WARMER_TAG = 'fluffy_discord.rapira.worker_warmer';

    public function getAlias(): string
    {
        return 'rapira';
    }

    /**
     * @param array<array-key, mixed> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        /** @var array{warmup: array{enabled: bool, learn: bool, learn_requests: int, manifest_path: ?string}, doctrine: array{preconnect: bool}, session: array{keep_connection: bool}, profiling: array{xhprof: array{enabled: string|bool, output_dir: ?string}, leak_report: array{enabled: bool, every_requests: int}}, vips: array{enabled: string|bool, max_operations: int, max_memory_mb: int, max_files: int}} $config */
        $config = $this->processConfiguration($configuration, $configs);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('services.php');

        $isProtobufAvailable = ContainerBuilder::willBeAvailable('google/protobuf', Message::class, ['fluffydiscord/rapira-symfony-bundle']);
        if ($isProtobufAvailable) {
            $loader->load('grpc.php');
            $container->registerAttributeForAutoconfiguration(AsGrpcService::class, static function (ChildDefinition $definition, AsGrpcService $attribute): void {
                $definition->addTag(GrpcHandlerPass::SERVICE_TAG, [GrpcHandlerPass::SERVICE_NAME_ATTRIBUTE => $attribute->name]);
            });
        }

        // with debug on, an app instance serves one request, so warming it up only adds to that request
        $isDebug = $container->getParameter('kernel.debug') === true;
        if ($config['warmup']['enabled'] && !$isDebug) {
            $this->registerWarmup($container, $config['warmup']);
        }

        $dbalInstalled = class_exists(\Doctrine\DBAL\Connection::class);
        if ($dbalInstalled) {
            $this->registerOpenTransactionListener($container);
        }

        if ($dbalInstalled && $config['doctrine']['preconnect']) {
            $this->registerDoctrinePreconnect($container);
        }

        if ($config['session']['keep_connection']) {
            $container->setDefinition(ReconnectingSessionHandlerFactory::class, new Definition(ReconnectingSessionHandlerFactory::class));
        }

        $this->registerXhprofProfiling($container, $config['profiling']['xhprof']);

        if ($config['profiling']['leak_report']['enabled']) {
            $this->registerLeakReporter($container, $config['profiling']['leak_report']['every_requests']);
        }

        $vipsEnabled = $this->shouldRegisterVipsCacheLimiter($config['vips']['enabled']);
        if ($vipsEnabled) {
            $this->registerVipsCacheLimiter($container, $config['vips']);
        }
    }

    /**
     * @param array{enabled: string|bool, max_operations: int, max_memory_mb: int, max_files: int} $vipsConfig
     */
    private function registerVipsCacheLimiter(ContainerBuilder $container, array $vipsConfig): void
    {
        $maxMemoryBytes = $vipsConfig['max_memory_mb'] * 1024 * 1024;

        $definition = new Definition(VipsCacheLimiter::class, [
            $vipsConfig['max_operations'],
            $maxMemoryBytes,
            $vipsConfig['max_files'],
            $vipsConfig['enabled'] === true,
        ]);
        $definition->addTag('kernel.event_listener', ['event' => WorkerBootingEvent::class, 'method' => '__invoke']);
        $container->setDefinition(VipsCacheLimiter::class, $definition);
    }

    private function shouldRegisterVipsCacheLimiter(string|bool $enabled): bool
    {
        if ($enabled === false) {
            return false;
        }

        return class_exists(\Jcupitt\Vips\Config::class);
    }

    /**
     * @param array{enabled: bool, learn: bool, learn_requests: int, manifest_path: ?string} $warmupConfig
     */
    private function registerWarmup(ContainerBuilder $container, array $warmupConfig): void
    {
        $container
            ->registerForAutoconfiguration(WorkerWarmerInterface::class)
            ->addTag(self::WORKER_WARMER_TAG);

        $manifestPath = $warmupConfig['manifest_path'] ?? '%kernel.cache_dir%/rapira/warmup.manifest.json';

        $storage = new Definition(WarmupManifestStorage::class, [
            $manifestPath,
            new Reference('filesystem'),
            new Reference('parameter_bag', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $container->setDefinition(WarmupManifestStorage::class, $storage);

        $learnedManifestWarmer = new Definition(LearnedManifestWarmer::class, [
            new Reference(WarmupManifestStorage::class),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $learnedManifestWarmer->addTag(self::WORKER_WARMER_TAG, ['priority' => 64]);
        $container->setDefinition(LearnedManifestWarmer::class, $learnedManifestWarmer);

        $containerPreloadWarmer = new Definition(ContainerPreloadWarmer::class, [
            '%kernel.build_dir%',
            new Reference(WarmupManifestStorage::class),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $containerPreloadWarmer->addTag(self::WORKER_WARMER_TAG, ['priority' => 48]);
        $container->setDefinition(ContainerPreloadWarmer::class, $containerPreloadWarmer);

        $routerWarmer = new Definition(RouterWarmer::class, [
            new Reference('router.default', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $routerWarmer->addTag(self::WORKER_WARMER_TAG, ['priority' => 32]);
        $container->setDefinition(RouterWarmer::class, $routerWarmer);

        $doctrineRegistryExists = interface_exists(\Doctrine\Persistence\ManagerRegistry::class);
        if ($doctrineRegistryExists) {
            $doctrineWarmer = new Definition(DoctrineWarmer::class, [
                new Reference('doctrine', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);
            $doctrineWarmer->addTag(self::WORKER_WARMER_TAG, ['priority' => 32]);
            $container->setDefinition(DoctrineWarmer::class, $doctrineWarmer);
        }

        $eventListenersWarmer = new Definition(EventListenersWarmer::class, [
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $eventListenersWarmer->addTag(self::WORKER_WARMER_TAG, ['priority' => 16]);
        $container->setDefinition(EventListenersWarmer::class, $eventListenersWarmer);

        $formRegistryExists = interface_exists(\Symfony\Component\Form\FormRegistryInterface::class);
        if ($formRegistryExists) {
            $formRegistryWarmer = new Definition(FormRegistryWarmer::class, [
                new TaggedIteratorArgument('form.type'),
                new Reference('form.registry', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);
            $formRegistryWarmer->addTag(self::WORKER_WARMER_TAG, ['priority' => 16]);
            $container->setDefinition(FormRegistryWarmer::class, $formRegistryWarmer);
        }

        $twigRuntimesWarmer = new Definition(TwigRuntimesWarmer::class, [
            new TaggedIteratorArgument('twig.runtime'),
        ]);
        $twigRuntimesWarmer->addTag(self::WORKER_WARMER_TAG, ['priority' => 16]);
        $container->setDefinition(TwigRuntimesWarmer::class, $twigRuntimesWarmer);

        $runner = new Definition(WorkerWarmupRunner::class, [
            new TaggedIteratorArgument(self::WORKER_WARMER_TAG),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $runner->addTag('kernel.event_listener', ['event' => WorkerBootingEvent::class, 'method' => '__invoke', 'priority' => 128]);
        $container->setDefinition(WorkerWarmupRunner::class, $runner);

        if ($warmupConfig['learn']) {
            $recorder = new Definition(WarmupManifestRecorder::class, [
                new Reference(WarmupManifestStorage::class),
                '%kernel.cache_dir%',
                $warmupConfig['learn_requests'],
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);
            $recorder->addTag('kernel.event_listener', ['event' => WorkerResponseSentEvent::class, 'method' => '__invoke']);
            $container->setDefinition(WarmupManifestRecorder::class, $recorder);
        }
    }

    private function registerOpenTransactionListener(ContainerBuilder $container): void
    {
        $definition = new Definition(OpenTransactionListener::class, [
            new Reference('doctrine', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $definition->addTag('kernel.event_listener', ['event' => WorkerRequestFinishedEvent::class, 'method' => '__invoke']);
        $container->setDefinition(OpenTransactionListener::class, $definition);
    }

    private function registerDoctrinePreconnect(ContainerBuilder $container): void
    {
        $definition = new Definition(DoctrinePreconnectListener::class, [
            new Reference('doctrine', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $definition->addTag('kernel.event_listener', ['event' => WorkerBootingEvent::class, 'method' => '__invoke']);
        $definition->addTag('kernel.event_listener', ['event' => WorkerRequestReceivedEvent::class, 'method' => 'onRequestReceived']);
        $definition->addTag('kernel.event_listener', ['event' => GrpcCallReceivedEvent::class, 'method' => 'onRequestReceived']);
        $container->setDefinition(DoctrinePreconnectListener::class, $definition);
    }

    /**
     * @param array{enabled: string|bool, output_dir: ?string} $xhprofConfig
     */
    private function registerXhprofProfiling(ContainerBuilder $container, array $xhprofConfig): void
    {
        $shouldRegister = $this->shouldRegisterXhprof($container, $xhprofConfig['enabled']);
        if (!$shouldRegister) {
            return;
        }

        $outputDir = $xhprofConfig['output_dir'] ?? $this->getDefaultXhprofOutputDir();

        $profiler = new Definition(XhprofRequestProfiler::class, [$outputDir]);
        $profiler->addTag('kernel.event_listener', ['event' => WorkerRequestReceivedEvent::class, 'method' => 'onRequestReceived']);
        $profiler->addTag('kernel.event_listener', ['event' => WorkerResponseSentEvent::class, 'method' => 'onResponseSent']);
        $profiler->addTag('kernel.event_listener', ['event' => WorkerRequestFailedEvent::class, 'method' => 'onRequestFailed']);
        $container->setDefinition(XhprofRequestProfiler::class, $profiler);
    }

    private function registerLeakReporter(ContainerBuilder $container, int $everyRequests): void
    {
        $definition = new Definition(LeakReporter::class, [$everyRequests]);
        $definition->addTag('kernel.event_listener', ['event' => WorkerRequestReceivedEvent::class, 'method' => '__invoke', 'priority' => 8]);
        $definition->addTag('kernel.event_listener', ['event' => GrpcCallReceivedEvent::class, 'method' => '__invoke', 'priority' => 8]);
        $container->setDefinition(LeakReporter::class, $definition);
    }

    private function shouldRegisterXhprof(ContainerBuilder $container, string|bool $enabled): bool
    {
        if ($enabled === false) {
            return false;
        }

        $xhprofLoaded = extension_loaded('xhprof');
        if (!$xhprofLoaded) {
            return false;
        }

        if ($enabled === true) {
            return true;
        }

        return (bool) $container->getParameter('kernel.debug');
    }

    private function getDefaultXhprofOutputDir(): string
    {
        $iniOutputDir = ini_get('xhprof.output_dir');
        $iniOutputDirUsable = is_string($iniOutputDir) && $iniOutputDir !== '';
        if ($iniOutputDirUsable) {
            return $iniOutputDir;
        }

        return sys_get_temp_dir() . '/xhprof';
    }
}
