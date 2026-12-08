# gRPC

Serve `.proto` services from Symfony services. Unary and server-streaming calls work.

Without `google/protobuf` or `ext-protobuf`, the bundle registers no gRPC services, and a worker of a `[grpc]` pool stops at start with an error naming both.

## Setup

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

> Rebuild both after every `.proto` change, then stop and start Rapira. Reloads keep the old descriptor set.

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

## Handler methods

Each RPC goes to the public method of the same name, matched case-insensitively: `GetInvoice` → `getInvoice()`. Its shape follows the RPC:

| RPC | Your method |
|---|---|
| `rpc A(Req) returns (Rep)` | `a(Req $request): Rep` |
| `rpc B(Req) returns (stream Rep)` | `b(Req $request): \Generator`; each `yield` sends one message |
| `rpc C(stream Req) returns (Rep)` | `c(#[MapGrpcRequestStream(Req::class)] iterable $requests): Rep` |
| `rpc D(stream Req) returns (stream Rep)` | `d(#[MapGrpcRequestStream(Req::class)] iterable $requests): \Generator` |

> Rapira 0.11.0 answers client-streaming (`C`) and bidi (`D`) calls with `UNIMPLEMENTED` before PHP runs, so methods of these two shapes don't get calls.

Type the first parameter as the generated request class to get one request message. Mark it `#[MapGrpcRequestStream]` (`FluffyDiscord\RapiraBundle\Attribute\MapGrpcRequestStream`) with the generated request class to get a request stream. Leave that parameter untyped or type it `iterable`, `mixed`, `\Traversable`, `\Iterator` or `\Generator`. Loop over it with `foreach`: each message is decoded when your loop reaches it, and the loop ends when the client stops sending.

If the method has a second parameter, it gets the call itself when its type is a `Rapira\Grpc\Call` subtype: `Rapira\Grpc\UnaryCall`, `ServerStreamingCall`, `ClientStreamingCall` or `BidiStreamingCall`, matching the RPC.

- `$call->getContext()` has the metadata, the deadline and the protocol.
- `$call->isCancelled()` turns `true` once the client cancels, disconnects or the deadline passes.
- `$call->getResponseMetadata()` adds response headers and trailers. Headers go out with the first `yield` of a stream.

The bundle sends what you return or yield, so leave `respond()` and `fail()` to it.

The bundle finds your handler methods when Symfony builds the container, so a call costs no reflection. Public methods with any other first parameter are skipped, so helpers can stay public. These mistakes stop the container build with a message naming the method:

- `#[MapGrpcRequestStream]` on a parameter of another type, such as `array`
- `#[MapGrpcRequestStream]` naming a class that isn't a generated message class
- two `#[AsGrpcService]` classes with a method for the same RPC
- required parameters beyond the request and the call

Decorators of an `#[AsGrpcService]` service get its calls, so give the outermost decorator the same public methods. Without them, the container build stops with `Cannot create lazy closure because its corresponding callable is invalid`.

RPCs with no method, or with a method that takes one request message where the RPC sends a stream (or the reverse), get `UNIMPLEMENTED`. At worker start, the bundle logs a warning in the Rapira log for each such RPC.

## Errors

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

> Client gone or deadline passed mid-stream → your generator gets `Rapira\Exception\WorkDiscardedException` at its `yield`, and a loop over `$requests` gets it while it waits for the next message. Catch it to clean up. `finally` blocks run either way.

## Rejecting calls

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

## Events

| Event | Payload |
|---|---|
| `GrpcCallReceivedEvent` | `Rapira\Grpc\Call`; before your method runs. Throw `GrpcException` to [reject the call](#rejecting-calls) |
| `GrpcCallFailedEvent` | `Rapira\Grpc\Call` + throwable; when your code or a listener throws anything but `GrpcException` |

gRPC workers also fire `WorkerBootingEvent` and `WorkerRequestFinishedEvent` from the [worker events](../README.md#events).

## Workers

Each call gets the HTTP worker's lifecycle. The kernel boots once, `services_resetter` runs after every call, a crash reboots the kernel, and Sentry gets one scope per call. Output your code prints (`echo`, `var_dump()`) is dropped and written to the Rapira log, as in HTTP. [Database connections](../README.md#database-connections) behave the same. With `doctrine.preconnect: true`, each call starts on a checked connection. Transactions a call leaves open are rolled back after the call whenever `doctrine/dbal` is installed.

Each worker runs one call at a time. The calls of one connection run on any idle worker of the pool. Streaming calls hold their worker until the stream ends. When every worker is busy, the other calls wait in the pool's queue.

Request streams keep their worker busy until the client stops sending or the deadline passes. Raise `workers` or set deadlines on your clients.

Not covered:

- client-streaming and bidi calls on Rapira 0.11.0 → `UNIMPLEMENTED` from Rapira, before PHP runs
- messages over 4 MiB → `RESOURCE_EXHAUSTED`; no setting raises the limit
- TLS → put a TLS proxy in front of the `[grpc]` listener
