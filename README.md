# Rapira Runtime for Symfony

Symfony runtime for [Rapira](https://github.com/rapira-rs/rapira). HTTP, plus unary and server-streaming gRPC.

DDEV users: see [DDEV add-on](#ddev-add-on).

## Features

- [HTTP worker](#usage) — kernel boots once, `services_resetter` runs *after* the response
- [Worker warmup](#worker-warmup) — zero-config; first request at steady-state speed
- [Streaming](#responsefile-streaming) — `StreamedResponse`, `StreamedJsonResponse`, `BinaryFileResponse`
- [Uploads](#uploads) — plain `UploadedFile`s
- [Graceful error handling](#error-handling) — kernel reboot after a crash, real `500` responses
- [gRPC](#grpc) — answer `.proto` services from Symfony services, with the same worker lifecycle as HTTP
- [Sentry](#sentry) — one scope per request
- [Database connections](#database-connections) — keep opened and usable across requests; a leftover transaction is rolled back after its request
- [xhprof profiling](#configuration)
- [Leak report](#leak-report) — names the classes that pile up in a worker
- [libvips cache limit](#configuration)

## Requirements

- PHP 8.4.29+ on 8.4, 8.5.14+ on 8.5, or 8.6.1+. Older releases can't run more than one worker with OPcache.
- Rapira >= 0.11
- Symfony `^7.4 || ^8`
- For gRPC: `google/protobuf` (or `ext-protobuf`) and `protoc`. Without one of them the bundle registers no gRPC services.

## Installation

```shell
composer require fluffydiscord/rapira-symfony-bundle
```

`config/bundles.php`:

```diff
 return [
+    FluffyDiscord\RapiraBundle\FluffyDiscordRapiraBundle::class => ['all' => true],
 ];
```

## Usage

1. Set the runtime:

```shell
composer config extra.runtime.class 'FluffyDiscord\RapiraBundle\Runtime\Runtime'
composer dump-autoload
```

2. Swap the kernel trait:

```diff
- use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
+ use FluffyDiscord\RapiraBundle\Kernel\RapiraMicroKernelTrait;

class Kernel extends BaseKernel
{
-    use MicroKernelTrait;
+    use RapiraMicroKernelTrait;
}
```

3. `rapira.toml` — point `entrypoint` at your `public/index.php`:

```toml
[http]
listen = "0.0.0.0:8000"

[http.pool]
entrypoint = "public/index.php"
mode = "dispatcher"
workers = 4
```

```shell
rapira serve rapira.toml
```

Full sample: [`rapira.toml`](rapira.toml).

`public/index.php` and `bin/console` stay untouched. Console and `classic` mode run the stock Symfony runner.

> To leave `composer.json` untouched, set `APP_RUNTIME` in `rapira.toml`. `.env` is read too late for it.
>
> ```toml
> [http.pool.env]
> APP_RUNTIME = 'FluffyDiscord\RapiraBundle\Runtime\Runtime'
> ```

### dev vs prod

|      | `mode`       | Code changes                  |
| ---- | ------------ | ----------------------------- |
| dev  | `classic`    | picked up on the next request |
| prod | `dispatcher` | restart Rapira                |

`rapira.dev.toml`:

```toml
[http]
listen = "0.0.0.0:8000"

[http.pool]
entrypoint = "public/index.php"
mode = "classic"
workers = 2
```

```shell
rapira serve rapira.dev.toml
```

> Leave out `[http.uploads]` here. Rapira won't start with it outside `dispatcher` mode.

## Configuration

`config/packages/rapira.yaml`

```yaml
rapira:
    warmup:
        enabled: true
        learn: true
        learn_requests: 30
        manifest_path: ~
    doctrine:
        preconnect: false
    session:
        keep_connection: true
    profiling:
        xhprof:
            enabled: false
            output_dir: ~
        leak_report:
            enabled: false
            every_requests: 1000
    vips:
        enabled: auto
        max_operations: 50
        max_memory_mb: 50
        max_files: 20
```

| Option | Default | Meaning |
|---|---|---|
| `warmup.enabled` | `true` | Master switch for the warmers and the recorder. See [Worker warmup](#worker-warmup). |
| `warmup.learn` | `true` | Record which classes and cache files real responses load, replay them at every later worker boot. |
| `warmup.learn_requests` | `30` | Stop recording after this many responses per worker. |
| `warmup.manifest_path` | `null` | `null` = `<kernel.cache_dir>/rapira/warmup.manifest.json`. Point outside the cache dir to keep learning across deploys. |
| `doctrine.preconnect` | `false` | Open PostgreSQL/MySQL/MariaDB connections at worker boot, check them at every request start. Needs `doctrine/dbal`. See [Database connections](#database-connections). |
| `session.keep_connection` | `true` | Keep the `PdoSessionHandler` connection open between requests; reconnect and retry when it dies. |
| `profiling.xhprof.enabled` | `false` | `true` = profile every request. `auto` = only with `kernel.debug` on. Both need `ext-xhprof`. |
| `profiling.xhprof.output_dir` | `null` | `null` = ini `xhprof.output_dir`, then `<sys_get_temp_dir>/xhprof`. |
| `profiling.leak_report.enabled` | `false` | Log the classes whose live object count keeps growing. See [Leak report](#leak-report). |
| `profiling.leak_report.every_requests` | `1000` | Requests between two object counts, per worker. |
| `vips.enabled` | `auto` | Cap libvips's process-wide cache at worker boot. Workers are threads of one process, so one cap covers all of them. `auto` = when `jcupitt/vips` is installed and FFI works in the worker (`ffi.enable=1`); otherwise no worker can load libvips, so nothing to cap. `true` = also log why it can't. |
| `vips.max_*` | `50` / `50` / `20` | libvips cache limits: operations, memory (MB), open files. |

## Worker warmup

The bundle warms during worker boot, before Rapira sends the first request. Zero config:

1. **Generic warmers** — router, Doctrine metadata, event listeners, form types, Twig runtimes, container preload class list. Missing dependencies are skipped.
2. **Learned manifest** — workers record what real traffic loads; every next worker replays it at boot. Invalidated when the container is rebuilt.

`dispatcher` mode only — the runtime sets `APP_RUNTIME_MODE=web=1&worker=1`, whatever `.env` says. `classic` mode keeps nothing warm, so warmup switches itself off.

All workers share one OPcache, so `opcache.memory_consumption` counts once, not per worker.

`opcache.preload` works too: point it at `config/preload.php`, from Symfony's recipe. The container preload warmer isn't needed then.

> Running Rapira as root? Also set `opcache.preload_user`.

### Warming your own services

```php
use FluffyDiscord\RapiraBundle\Warmup\WorkerWarmerInterface;

class MyCacheWarmer implements WorkerWarmerInterface
{
    public function __construct(private readonly MyExpensiveService $service)
    {
    }

    public function warmup(): void
    {
        $this->service->buildInMemoryIndexes();
    }
}
```

Autoconfigured. Or listen to `WorkerBootingEvent`.

## Response/file streaming

`StreamedResponse` and `StreamedJsonResponse` stream as they go and send `X-Accel-Buffering: no`. Callbacks must `echo` — a `\Generator` callback never runs:

```diff
 return new StreamedResponse(
-    function (): \Generator {
-        yield "data";
+    function (): void {
+        echo "data";
     }
 );
```

For a long-lived stream (SSE), call `set_time_limit(0)` in the callback, since `max_execution_time` counts its `sleep()` too.

`BinaryFileResponse` inside the `[http.sendfile]` root → Rapira sends it straight from disk. Outside it, or with `deleteFileAfterSend()` → streamed through PHP.

## Request data

Superglobals aren't per-request. Use the `Request`:

- `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES` are empty.
- `$_SERVER` holds the server env and `[http.pool.env]`, never the current request.
- `echo` / `header()` outside a streamed callback are dropped — return a `Response`.
- With `framework.http_cache` on, a `Request` you keep after the response is emptied. Copy what you need first.

## Uploads

Rapira parses multipart bodies, you get regular `UploadedFile`s. `move()` works as usual.

```toml
[http.uploads]
dir = "/tmp"
max_file_size_mb = 16
max_files = 20
```

Over the limit → `413`.

## Error handling

| Failure | dev (`kernel.debug`) | prod |
|---|---|---|
| exception in your code | Symfony's exception page | Symfony's error page |
| exception escaping Symfony | `HtmlErrorRenderer` page | bare `500`, empty body |
| exception after headers were sent | response cut off | response cut off |

- Escaping exception → kernel reboots; the next request gets a clean container.
- Details go to the Rapira log and Sentry if installed.
- Over `max_execution_time` or `memory_limit` → `502`; the next request works.

`max_execution_time` counts wall time, `sleep()` and database waits included. To count only CPU time, set `execution_clock = "cpu"` in `[http.pool]`.

**Set a hard limit per request:**

`rapira.toml`

```toml
[http.pool]
request_terminate_timeout_secs = 60
```

Over the limit → `502`; the next request works.

> Calls blocked in native code (database driver, socket) can keep waiting past the limit, so set socket and database timeouts too. If every worker is still blocked 5 seconds later, Rapira exits with code `124`.

Not covered:

- kernel boot failure — no error page, just a PHP fatal in the Rapira log
- Rapira `worker` mode — stock Symfony runner, no worker loop; use `dispatcher`
- a custom or decorated `http_cache.store` — its in-memory key map isn't cleared between requests
- duplicate backend calls for an uncached URL with `framework.http_cache` — Symfony only locks stale entries, so each worker can call your app at once

## gRPC

Serve a `.proto` service from a Symfony service. Unary and server-streaming methods work.

1. `proto/billing/v1/invoice.proto`:

```protobuf
syntax = "proto3";

package billing.v1;

option php_namespace = "Proto\\Billing\\V1";
option php_metadata_namespace = "Proto\\GPBMetadata";

message GetInvoiceRequest {
  string id = 1;
}

message ListInvoicesRequest {
  string customer_id = 1;
}

message Invoice {
  string id = 1;
  int64 total = 2;
}

service InvoiceService {
  rpc GetInvoice(GetInvoiceRequest) returns (Invoice);
  rpc ListInvoices(ListInvoicesRequest) returns (stream Invoice);
}
```

2. Build the descriptor set for Rapira and the message classes for PHP:

```shell
composer require google/protobuf
mkdir -p generated
protoc --include_imports --descriptor_set_out=api.binpb -I proto proto/billing/v1/invoice.proto
protoc --php_out=generated -I proto proto/billing/v1/invoice.proto
```

`composer.json`:

```diff
 "autoload": {
     "psr-4": {
-        "App\\": "src/"
+        "App\\": "src/",
+        "Proto\\": "generated/Proto/"
     }
 },
```

```shell
composer dump-autoload
```

> Rebuild both after every `.proto` change, then stop and start Rapira. A reload keeps the old descriptor set.

3. Add the gRPC listener and its pool to `rapira.toml`. `descriptor_set` is a path relative to the directory of `rapira.toml`:

```diff
 [http.pool]
 entrypoint = "public/index.php"
 mode = "dispatcher"
 workers = 4
+
+[grpc]
+listen = "0.0.0.0:50051"
+descriptor_set = "api.binpb"
+
+[grpc.pool]
+entrypoint = "public/index.php"
+mode = "dispatcher"
+workers = 4
```

Both pools run the same `public/index.php`. The bundle runs its gRPC worker loop in each `[grpc.pool]` worker.

> The pool serves the services of every `.proto` file that no other file in the descriptor set imports. To serve a service of an imported file, list every service to serve under `[grpc]`: `services = ["billing.v1.InvoiceService", "billing.v1.RefundService"]`.

4. `src/Grpc/InvoiceService.php`:

```php
namespace App\Grpc;

use App\Repository\InvoiceRepository;
use FluffyDiscord\RapiraBundle\Attribute\AsGrpcService;
use Proto\Billing\V1\GetInvoiceRequest;
use Proto\Billing\V1\Invoice;
use Proto\Billing\V1\ListInvoicesRequest;
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\StatusCode;

#[AsGrpcService('billing.v1.InvoiceService')]
readonly class InvoiceService
{
    public function __construct(
        private InvoiceRepository $invoices,
    )
    {
    }

    public function getInvoice(GetInvoiceRequest $request): Invoice
    {
        $invoice = $this->invoices->find($request->getId());
        if ($invoice === null) {
            throw new GrpcException(StatusCode::NotFound, 'no invoice ' . $request->getId());
        }

        return new Invoice(['id' => $invoice->getId(), 'total' => $invoice->getTotal()]);
    }

    public function listInvoices(ListInvoicesRequest $request, ServerStreamingCall $call): \Generator
    {
        $invoices = $this->invoices->findBy(['customerId' => $request->getCustomerId()]);
        $call->getResponseMetadata()->addHeader('x-invoice-count', (string) \count($invoices));

        foreach ($invoices as $invoice) {
            yield new Invoice(['id' => $invoice->getId(), 'total' => $invoice->getTotal()]);
        }
    }
}
```

Autoconfigured. `#[AsGrpcService]` takes the full service name, package included: `billing.v1.InvoiceService`. `InvoiceRepository` is your app's Doctrine repository of invoice entities.

5. Run it:

```shell
rapira serve rapira.toml
grpcurl -plaintext -protoset api.binpb -d '{"id": "42"}' 127.0.0.1:50051 billing.v1.InvoiceService/GetInvoice
```

Each RPC goes to the public method of the same name, matched case-insensitively: `GetInvoice` → `getInvoice()`. Its shape follows the RPC:

| RPC | Your method |
|---|---|
| `rpc A(Req) returns (Rep)` | `a(Req $request): Rep` |
| `rpc B(Req) returns (stream Rep)` | `b(Req $request): \Generator`; each `yield` sends one message |
| `rpc C(stream Req) returns (Rep)` | `c(#[MapGrpcRequestStream(Req::class)] iterable $requests): Rep` |
| `rpc D(stream Req) returns (stream Rep)` | `d(#[MapGrpcRequestStream(Req::class)] iterable $requests): \Generator` |

> Rapira 0.11.0 answers client-streaming (`C`) and bidi (`D`) calls with `UNIMPLEMENTED` before PHP runs, so methods of these two shapes don't get calls.

Type the first parameter as the generated request class to get one request message. Mark it `#[MapGrpcRequestStream]` (`FluffyDiscord\RapiraBundle\Attribute\MapGrpcRequestStream`) with the generated request class to get a request stream. Leave that parameter untyped or type it `iterable`, `mixed`, `\Traversable`, `\Iterator` or `\Generator`. Loop over it with `foreach`: each message is decoded when your loop reaches it, and the loop ends when the client stops sending.

The bundle finds these methods when Symfony builds the container, so a call costs no reflection. Public methods with any other first parameter are skipped, so helpers can stay public. These mistakes stop the container build with a message naming the method:

- `#[MapGrpcRequestStream]` on a parameter of another type, such as `array`
- `#[MapGrpcRequestStream]` naming a class that isn't a generated message class
- two `#[AsGrpcService]` classes with a method for the same RPC
- required parameters beyond the request and the call

Decorators of an `#[AsGrpcService]` service get its calls, so give the outermost decorator the same public methods. Without them, the container build stops with `Cannot create lazy closure because its corresponding callable is invalid`.

RPCs with no method, or with a method that takes one request message where the RPC sends a stream (or the reverse), get `UNIMPLEMENTED`. At worker start, the bundle logs a warning in the Rapira log for each such RPC.

If the method has a second parameter, it gets the call itself when its type is a `Rapira\Grpc\Call` subtype: `Rapira\Grpc\UnaryCall`, `ServerStreamingCall`, `ClientStreamingCall` or `BidiStreamingCall`, matching the RPC.

- `$call->getContext()` has the metadata, the deadline and the protocol.
- `$call->isCancelled()` turns `true` once the client cancels, disconnects or the deadline passes.
- `$call->getResponseMetadata()` adds response headers and trailers. Headers go out with the first `yield` of a stream.

The bundle sends what you return or yield, so leave `respond()` and `fail()` to it.

## gRPC errors

| Situation | Client gets |
|---|---|
| your method returns a message | `OK` and the message |
| your generator yields and ends | each message as it's yielded, then `OK` |
| `GrpcException` from your method or a `GrpcCallReceivedEvent` listener | the exception's status |
| `GrpcException` from your generator after some yields | the messages sent so far, then the exception's status |
| any other exception, also mid-stream | `INTERNAL`: the exception message with `kernel.debug` on, `internal error` without |
| your method returns no message for a single reply, or no `\Generator` for a reply stream | `INTERNAL` |
| your code uses the open call wrongly, for example by adding a response header after the first `yield` | `INTERNAL` |
| request bytes that don't decode into the request class, also mid-stream | `INVALID_ARGUMENT` |
| no method for the RPC, or one that takes one request message where the RPC sends a stream, or the reverse | `UNIMPLEMENTED` |
| client-streaming or bidi calls on Rapira 0.11.0 | `UNIMPLEMENTED` from Rapira; your method doesn't run |
| the client cancels, disconnects or the deadline passes | nothing more; `DEADLINE_EXCEEDED` for a passed deadline |

- `INTERNAL` is a crash: `GrpcCallFailedEvent`, the Rapira log and Sentry (if installed) get it, and the kernel reboots. The next call gets a clean container.
- `GrpcException`, `INVALID_ARGUMENT` and `UNIMPLEMENTED` don't reboot the kernel, so a client can't force reboots with bad requests.
- Rapira already closed the call (client gone, deadline passed) → the exception it throws goes to the Rapira log as `call closed by host`. Nothing is sent, and the kernel doesn't reboot.
- RPCs the pool serves with no method in an `#[AsGrpcService]` class → a warning in the Rapira log at worker start.

> Client gone or deadline passed mid-stream → your generator gets `Rapira\Exception\WorkDiscardedException` at its `yield`, and a loop over `$requests` gets it while it waits for the next message. Catch it to clean up. `finally` blocks run either way.

## Rejecting gRPC calls

Reject a call before your method runs: throw `GrpcException` from a `GrpcCallReceivedEvent` listener. The client gets the exception's status:

```php
namespace App\Grpc;

use FluffyDiscord\RapiraBundle\Event\Grpc\GrpcCallReceivedEvent;
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\StatusCode;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
readonly class GrpcTokenListener
{
    public function __construct(
        #[Autowire(env: 'GRPC_TOKEN')]
        private string $token,
    )
    {
    }

    public function __invoke(GrpcCallReceivedEvent $event): void
    {
        $authorization = $event->call->getContext()->metadata->values('authorization');

        $isAuthorized = hash_equals('Bearer ' . $this->token, implode(',', $authorization));
        if (!$isAuthorized) {
            throw new GrpcException(StatusCode::Unauthenticated, 'missing or invalid token');
        }
    }
}
```

> Rapira's `auth` interceptor checks fixed bearer tokens before PHP runs, with no listener: `interceptors = ["auth"]` under `[grpc]`, plus a `[grpc.auth]` table with `tokens_file`, a file with one token per line.

## gRPC workers

Each call gets the HTTP worker's lifecycle. The kernel boots once, `services_resetter` runs after every call, a crash reboots the kernel, and Sentry gets one scope per call. Output your code prints (`echo`, `var_dump()`) is dropped and written to the Rapira log, as in HTTP. [Database connections](#database-connections) behave the same. With `doctrine.preconnect: true`, each call starts on a checked connection. A transaction a call left open is rolled back after the call whenever `doctrine/dbal` is installed.

Each worker runs one call at a time. The calls of one connection run on any idle worker of the pool. Streaming calls hold their worker until the stream ends. When every worker is busy, the other calls wait in the pool's queue.

Request streams keep their worker busy until the client stops sending or the deadline passes. Raise `workers` or set deadlines on your clients.

Not covered:

- client-streaming and bidi calls on Rapira 0.11.0 → `UNIMPLEMENTED` from Rapira, before PHP runs
- messages over 4 MiB → `RESOURCE_EXHAUSTED`; no setting raises the limit
- TLS → put a TLS proxy in front of the `[grpc]` listener

## Sentry

```shell
composer require sentry/sentry-symfony
```

Configure as usual.

## Database connections

**Each worker keeps one connection per Doctrine connection plus one for sessions if using PDO sessions, and replaces them when the server drops them.** PostgreSQL, MySQL and MariaDB.

| | Stock Symfony | This bundle |
|---|---|---|
| Doctrine connection | opened on first query | `doctrine.preconnect: true` → opened at worker boot |
| Doctrine, server dropped the connection | first query of the next request fails | `doctrine.preconnect: true` → `SELECT 1` at request start, reconnect before your code runs |
| `PdoSessionHandler` | new connection every request | one persistent connection per worker |
| `PdoSessionHandler`, server dropped the connection | session request fails | reconnect, re-run the failed query, carry on |
| `PdoSessionHandler::LOCK_ADVISORY`, failed request | lock dies with the connection | lock released before the retry |
| Request ends with an open transaction | process exit rolls it back | rolled back after the response, error logged with the request |

A transaction never outlives its request. Code that starts one and throws before it commits or rolls back is common (Sylius' `ResourceUpdateHandler` does it on any non-optimistic-lock error). Without this, the next requests on that worker run inside the leftover transaction. Nothing they write commits, and their row locks block every other worker.

Turn off DoctrineBundle's idle timeout. Otherwise it closes the connection 10 minutes after connecting:

`config/packages/doctrine.yaml`

```diff
 doctrine:
     dbal:
         url: '%env(resolve:DATABASE_URL)%'
+        idle_connection_ttl: 0
```

Sessions are covered when `framework.session.handler_id` is a DSN (`'%env(DATABASE_URL)%'`) or your own `PdoSessionHandler` service built from a DSN.

> Pass a DSN, not a `\PDO` instance. The bundle can't reopen a `\PDO` you created.

Not covered:

- a connection that dies mid-request in Doctrine — DBAL reconnects on the next query, the failed query isn't retried

## Leak report

Find out what a worker keeps between requests:

`config/packages/rapira.yaml`

```yaml
rapira:
    profiling:
        leak_report:
            enabled: true
```

> Off by default. Every count runs a full garbage collection, which stalls that request, so turn it on only while you hunt a leak.

After every `every_requests` requests, each worker collects garbage and counts its live objects per class. Classes that grew in two intervals in a row are logged as a warning, top 20 by growth:

```text
2026-12-08T11:35:49Z  WARN app: [rapira-symfony] live objects grew in two consecutive intervals of 1000 requests: App\Entity\Product +1000
```

gRPC calls count toward `every_requests` too, one call as one request.

> The first report can come only after 3 × `every_requests` requests on one app instance. Recycles (`max_requests`, a reload, a crash) start the count over, so keep `max_requests` above that.

Rapira logs only errors by default. Show the warnings:

`rapira.toml`

```toml
[log.targets]
app = "warn"
```

## Events

| Event | Payload |
|---|---|
| `WorkerBootingEvent` | — |
| `WorkerRequestReceivedEvent` | `Rapira\Http\Request` |
| `WorkerResponseSentEvent` | Symfony `Request` + `Response` |
| `WorkerRequestFailedEvent` | `Rapira\Http\Request` + throwable |
| `WorkerRequestFinishedEvent` | `Rapira\Http\Request` or `null`, always `null` for gRPC; after every request or call, before `services_resetter` |
| `GrpcCallReceivedEvent` | `Rapira\Grpc\Call`; throw `GrpcException` to [reject the call](#rejecting-grpc-calls) |
| `GrpcCallFailedEvent` | `Rapira\Grpc\Call` + throwable |

## Developing with Symfony and Rapira

Same rules as RoadRunner — see [Developing with Symfony and RoadRunner](https://github.com/FluffyDiscord/roadrunner-symfony-bundle#developing-with-symfony-and-roadrunner): stateless services, static form defaults, lean `User` session serialization.

Workers are threads of one process. They share the PID, `setlocale()` and `umask()`, so a `setlocale()` call in one request changes the locale for requests on every worker.

Each worker serves one request at a time: its kernel, services and database connection belong to the request in progress. To serve more requests at once, raise `workers`.

## DDEV add-on

```shell
ddev add-on get FluffyDiscord/ddev-rapira
```

See the [add-on repository](https://github.com/FluffyDiscord/ddev-rapira) for configuration and usage.

## Testing

```shell
tests/docker-qa.sh                # Mago analyzer + PHPUnit
tests/docker/run-integration.sh   # integration suite against the real Rapira binary
```
