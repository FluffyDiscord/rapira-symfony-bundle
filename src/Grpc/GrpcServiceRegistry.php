<?php

namespace FluffyDiscord\RapiraBundle\Grpc;

use Google\Protobuf\Internal\Message;
use Psr\Container\ContainerInterface;
use Rapira\Grpc\Call;

class GrpcServiceRegistry
{
    public const string SERVICE_TAG = 'rapira.grpc_service';

    public const string SERVICE_NAME_ATTRIBUTE = 'service';

    /**
     * @var array<string, ?GrpcHandler>
     */
    private array $handlers = [];

    public function __construct(
        private readonly ContainerInterface $services,
    )
    {
    }

    public function hasService(string $name): bool
    {
        return $this->services->has($name);
    }

    public function findHandler(string $fullMethod): ?GrpcHandler
    {
        $isResolved = \array_key_exists($fullMethod, $this->handlers);
        if ($isResolved) {
            return $this->handlers[$fullMethod];
        }

        $handler = $this->createHandler($fullMethod);
        $this->handlers[$fullMethod] = $handler;

        return $handler;
    }

    private function createHandler(string $fullMethod): ?GrpcHandler
    {
        $nameParts = explode('/', $fullMethod, 2);
        $namePartCount = \count($nameParts);
        if ($namePartCount !== 2) {
            return null;
        }

        [$serviceName, $rpcName] = $nameParts;

        $hasService = $this->services->has($serviceName);
        if (!$hasService) {
            return null;
        }

        $service = $this->services->get($serviceName);
        $isObject = \is_object($service);
        if (!$isObject) {
            return null;
        }

        $method = $this->findPublicMethod($service, $rpcName);
        if ($method === null) {
            return null;
        }

        $requestClass = $this->getRequestClass($method);
        if ($requestClass === null) {
            return null;
        }

        $takesCall = $this->takesCall($method);
        $passedArgumentCount = $takesCall ? 2 : 1;
        $requiredParameterCount = $method->getNumberOfRequiredParameters();
        if ($requiredParameterCount > $passedArgumentCount) {
            return null;
        }

        return new GrpcHandler($method->getClosure($service), $requestClass, $takesCall);
    }

    private function findPublicMethod(object $service, string $rpcName): ?\ReflectionMethod
    {
        $hasMethod = method_exists($service, $rpcName);
        if (!$hasMethod) {
            return null;
        }

        $method = new \ReflectionMethod($service, $rpcName);
        $isPublic = $method->isPublic();
        if (!$isPublic) {
            return null;
        }

        return $method;
    }

    /**
     * @return class-string<Message>|null
     */
    private function getRequestClass(\ReflectionMethod $method): ?string
    {
        $firstParameter = $method->getParameters()[0] ?? null;
        $type = $firstParameter?->getType();
        if (!$type instanceof \ReflectionNamedType) {
            return null;
        }

        $className = $type->getName();
        if (!is_subclass_of($className, Message::class)) {
            return null;
        }

        return $className;
    }

    private function takesCall(\ReflectionMethod $method): bool
    {
        $secondParameter = $method->getParameters()[1] ?? null;
        $type = $secondParameter?->getType();
        if (!$type instanceof \ReflectionNamedType) {
            return false;
        }

        return is_a($type->getName(), Call::class, true);
    }
}
