<?php

namespace FluffyDiscord\RapiraBundle\Worker;

use FluffyDiscord\RapiraBundle\Event\Worker\WorkerBootingEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerRequestFailedEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerRequestReceivedEvent;
use FluffyDiscord\RapiraBundle\Event\Worker\WorkerResponseSentEvent;
use FluffyDiscord\RapiraBundle\ErrorHandler\DebugErrorPage;
use FluffyDiscord\RapiraBundle\ErrorHandler\MinimalErrorPage;
use FluffyDiscord\RapiraBundle\Factory\SymfonyRequestFactoryInterface;
use FluffyDiscord\RapiraBundle\Writer\BinaryFileResponseWriter;
use FluffyDiscord\RapiraBundle\Writer\ResponseWriter;
use Rapira\Exception\RapiraThrowable;
use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\ClientStreamingCall;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\UnaryCall;
use Rapira\Http\Exchange;
use Sentry\State\HubInterface as SentryHubInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

class HttpWorker extends AbstractWorker
{
    private ?Request $requestInFlight = null;

    public function __construct(
        KernelInterface                                 $kernel,
        private readonly DispatcherInterface            $dispatcher,
        private readonly SymfonyRequestFactoryInterface $requestFactory,
        ?SentryHubInterface                             $sentryHub,
    )
    {
        parent::__construct($kernel, $sentryHub);
    }

    public function start(): void
    {
        $this->log('rapira dispatcher worker started');

        $this->prepare();

        while (true) {
            $exchange = $this->dispatcher->receive();
            if ($exchange === null) {
                break;
            }

            $this->handleExchange($exchange);

            // @invariant Drop the last reference before the blocking receive(), so the host's
            // Work::__destruct can fail an exchange we never finalized.
            unset($exchange);
        }
    }

    public function serveOnce(Exchange|UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall $unit): void
    {
        assert($unit instanceof Exchange);

        $this->prepare();
        $this->handleExchange($unit);
    }

    private function prepare(): void
    {
        ignore_user_abort(true);
        register_shutdown_function($this->removeUploadsOfRequestInFlight(...));

        $this->kernel->boot();
        $this->preloadResponseClasses();

        $this->getEventDispatcher()->dispatch(new WorkerBootingEvent());
    }

    // @mago-expect lint:halstead
    private function handleExchange(Exchange $exchange): void
    {
        $failed = false;
        $rapiraRequest = null;
        $request = null;
        $response = null;
        $writer = null;
        $containerHandlingRequest = null;

        try {
            $this->beginUnitOfWork();

            $rapiraRequest = $exchange->getRequest();
            $this->getEventDispatcher()->dispatch(new WorkerRequestReceivedEvent($rapiraRequest));

            $request = $this->requestFactory->createRequest($rapiraRequest);
            $this->requestInFlight = $request;
            $containerHandlingRequest = $this->kernel->getContainer();
            $response = $this->kernel->handle($request);

            $writer = $this->createWriter($response, $request);
            $writer->write($exchange);

            if ($this->kernel instanceof TerminableInterface) {
                $this->kernel->terminate($request, $response);
            }

            $this->getEventDispatcher()->dispatch(new WorkerResponseSentEvent($request, $response));
        } catch (RapiraThrowable $throwable) {
            $this->logClosedByHost('exchange', $throwable);
        } catch (\Throwable $throwable) {
            if ($rapiraRequest !== null) {
                $this->getEventDispatcher()->dispatch(new WorkerRequestFailedEvent($rapiraRequest, $throwable));
            }

            $this->sentryHub?->captureException($throwable);
            $this->log((string) $throwable);

            $headAlreadyWritten = $writer?->isHeadWritten() ?? false;
            if (!$headAlreadyWritten) {
                $this->writeErrorResponse($exchange, $throwable);
            }

            $failed = true;
        } finally {
            $this->dropStrayOutput();

            $this->removeUploadsOfRequestInFlight();
            $this->requestInFlight = null;

            $this->finishUnitOfWork($rapiraRequest);

            if ($request !== null) {
                $this->breakSessionFactoryCycle($request);
            }

            $this->releaseHttpCacheState($containerHandlingRequest, $request, $response);
            $this->releaseRequestFromErrorHandler();

            $this->endUnitOfWork($failed);
        }
    }

    private function releaseHttpCacheState(
        ?ContainerInterface $container,
        ?Request            $request,
        ?Response           $response,
    ): void
    {
        if ($container === null) {
            return;
        }

        $isHttpCacheBuilt = $container->initialized('http_cache');
        if (!$isHttpCacheBuilt) {
            return;
        }

        $httpCache = $container->get('http_cache');
        if (!$httpCache instanceof HttpCache) {
            return;
        }

        $httpCache->getStore()->cleanup();

        $wasHandled = $request !== null && $response !== null && $httpCache->getTraces() !== [];
        if ($wasHandled) {
            $request->initialize();
            $httpCache->getRequest()->initialize();
        }
    }

    private function removeUploadsOfRequestInFlight(): void
    {
        if ($this->requestInFlight !== null) {
            $this->removeUploadedFiles($this->requestInFlight);
        }
    }

    private function removeUploadedFiles(Request $request): void
    {
        $files = $request->files->all();
        array_walk_recursive($files, static function (mixed $file): void {
            if (!$file instanceof UploadedFile) {
                return;
            }

            $path = $file->getPathname();
            $isFileLeft = is_file($path);
            if ($isFileLeft) {
                unlink($path);
            }
        });
    }

    private function breakSessionFactoryCycle(Request $request): void
    {
        $hasPendingFactory = $request->hasSession() && !$request->hasSession(true);
        if (!$hasPendingFactory) {
            return;
        }

        $request->setSessionFactory(static fn (): never => throw new SessionNotFoundException('The session is gone because the request has finished.'));
    }

    private function releaseRequestFromErrorHandler(): void
    {
        $exceptionHandler = get_exception_handler();
        $isSymfonyHandler = \is_array($exceptionHandler) && $exceptionHandler[0] instanceof ErrorHandler;
        if ($isSymfonyHandler) {
            $exceptionHandler[0]->setExceptionHandler(null);
        }
    }

    private function createWriter(Response $response, Request $request): ResponseWriter
    {
        $keepContentLength = $request->getMethod() === Request::METHOD_HEAD;

        if ($response instanceof BinaryFileResponse) {
            return new BinaryFileResponseWriter($response, $keepContentLength);
        }

        return new ResponseWriter($response, $keepContentLength);
    }

    private function writeErrorResponse(Exchange $exchange, \Throwable $throwable): void
    {
        // @mago-expect lint:no-empty-catch-clause
        try {
            $isDebug = $this->kernel->isDebug();
            if ($isDebug) {
                $html = DebugErrorPage::render($throwable);
                $exchange->writeHead(500, ['content-type' => ['text/html; charset=utf-8']]);
                $exchange->writeBody($html, true);

                return;
            }

            $exchange->writeHead(500, []);
            $exchange->writeBody('', true);
        } catch (RapiraThrowable) {
        } catch (\Throwable) {
            $this->writeMinimalErrorPage($exchange);
        }
    }

    private function writeMinimalErrorPage(Exchange $exchange): void
    {
        // @mago-expect lint:no-empty-catch-clause
        try {
            $html = MinimalErrorPage::render(500, null);
            $exchange->writeHead(500, ['content-type' => ['text/html; charset=utf-8']]);
            $exchange->writeBody($html, true);
        } catch (\Throwable) {
        }
    }

    // @mago-ignore analysis:unused-statement(3)
    private function preloadResponseClasses(): void
    {
        class_exists(StreamedResponse::class);
        class_exists(StreamedJsonResponse::class);
        class_exists(BinaryFileResponse::class);
    }
}
