<?php

namespace FluffyDiscord\RapiraBundle\DependencyInjection\Compiler;

use FluffyDiscord\RapiraBundle\Attribute\MapGrpcRequestStream;
use FluffyDiscord\RapiraBundle\Grpc\GrpcHandler;
use FluffyDiscord\RapiraBundle\Worker\GrpcWorker;
use Google\Protobuf\Internal\Message;
use Rapira\Grpc\Call;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;

readonly class GrpcHandlerPass implements CompilerPassInterface
{
    public const string SERVICE_TAG = 'rapira.grpc_service';

    public const string SERVICE_NAME_ATTRIBUTE = 'service';

    private const string HANDLER_ID_PREFIX = '.rapira.grpc_handler.';

    private const array REQUEST_STREAM_TYPES = ['iterable', 'mixed', \Traversable::class, \Iterator::class, \Generator::class];

    public function process(ContainerBuilder $container): void
    {
        $isGrpcEnabled = $container->hasDefinition(GrpcWorker::class);
        if (!$isGrpcEnabled) {
            return;
        }

        $handlers = [];
        $handlerMethods = [];
        foreach ($container->findTaggedServiceIds(self::SERVICE_TAG, true) as $serviceId => $tags) {
            $serviceClass = $this->getServiceClass($container, $serviceId);

            foreach ($tags as $tag) {
                $serviceName = $this->getServiceName($serviceId, $tag);

                foreach ($serviceClass->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                    $handler = $this->createHandler($serviceId, $method);
                    if ($handler === null) {
                        continue;
                    }

                    $handlerKey = strtolower($serviceName . '/' . $method->name);
                    $existingMethod = $handlerMethods[$handlerKey] ?? null;
                    if ($existingMethod !== null) {
                        throw new InvalidArgumentException(sprintf('gRPC methods "%s" and "%s::%s()" both handle "%s/%s".', $existingMethod, $method->class, $method->name, $serviceName, $method->name));
                    }

                    $handlerMethods[$handlerKey] = $method->class . '::' . $method->name . '()';
                    $container->setDefinition(self::HANDLER_ID_PREFIX . $handlerKey, $handler);
                    $handlers[$handlerKey] = new Reference(self::HANDLER_ID_PREFIX . $handlerKey);
                }
            }
        }

        $container
            ->register(GrpcHandler::LOCATOR_ID, ServiceLocator::class)
            ->setPublic(true)
            ->setArguments([$handlers])
            ->addTag('container.service_locator');
    }

    /**
     * @return \ReflectionClass<object>
     */
    private function getServiceClass(ContainerBuilder $container, string $serviceId): \ReflectionClass
    {
        $class = $container->getParameterBag()->resolveValue($container->findDefinition($serviceId)->getClass());

        $isClassName = \is_string($class);
        $serviceClass = $isClassName ? $container->getReflectionClass($class) : null;
        if ($serviceClass === null) {
            throw new InvalidArgumentException(sprintf('The class of gRPC service "%s" cannot be found.', $serviceId));
        }

        return $serviceClass;
    }

    private function getServiceName(string $serviceId, mixed $tag): string
    {
        $isTagAttributes = \is_array($tag);
        $serviceName = $isTagAttributes ? $tag[self::SERVICE_NAME_ATTRIBUTE] ?? null : null;

        $isServiceName = \is_string($serviceName);
        if (!$isServiceName) {
            throw new InvalidArgumentException(sprintf('Service "%s" has the "%s" tag without a "%s" attribute.', $serviceId, self::SERVICE_TAG, self::SERVICE_NAME_ATTRIBUTE));
        }

        return $serviceName;
    }

    private function createHandler(string $serviceId, \ReflectionMethod $method): ?Definition
    {
        $isInstanceMethod = !$method->isStatic() && !$method->isConstructor();
        if (!$isInstanceMethod) {
            return null;
        }

        $firstParameter = $method->getParameters()[0] ?? null;
        if ($firstParameter === null) {
            return null;
        }

        $requestStream = $this->findRequestStream($firstParameter);
        if ($requestStream === null) {
            $requestClass = $this->findRequestClass($firstParameter);
        } else {
            $requestClass = $this->getStreamMessageClass($method, $firstParameter, $requestStream);
        }

        if ($requestClass === null) {
            return null;
        }

        $takesCall = $this->takesCall($method);
        $passedArgumentCount = $takesCall ? 2 : 1;
        $requiredParameterCount = $method->getNumberOfRequiredParameters();
        if ($requiredParameterCount > $passedArgumentCount) {
            throw new InvalidArgumentException(sprintf('gRPC handler "%s::%s()" requires %d parameters, it gets the request and optionally the call.', $method->class, $method->name, $requiredParameterCount));
        }

        $closure = (new Definition(\Closure::class))
            ->setFactory([\Closure::class, 'fromCallable'])
            ->setArguments([[new Reference($serviceId), $method->name]])
            ->setLazy(true);

        return new Definition(GrpcHandler::class, [$closure, $requestClass, $requestStream !== null, $takesCall]);
    }

    /**
     * @return class-string<Message>|null
     */
    private function findRequestClass(\ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();
        if (!$type instanceof \ReflectionNamedType) {
            return null;
        }

        $className = $type->getName();
        if (!is_subclass_of($className, Message::class)) {
            return null;
        }

        return $className;
    }

    private function findRequestStream(\ReflectionParameter $parameter): ?MapGrpcRequestStream
    {
        $attribute = $parameter->getAttributes(MapGrpcRequestStream::class)[0] ?? null;

        return $attribute?->newInstance();
    }

    /**
     * @return class-string<Message>
     */
    private function getStreamMessageClass(\ReflectionMethod $method, \ReflectionParameter $parameter, MapGrpcRequestStream $requestStream): string
    {
        $acceptsGenerator = $this->acceptsGenerator($parameter);
        if (!$acceptsGenerator) {
            throw new InvalidArgumentException(sprintf('Parameter "$%s" of gRPC handler "%s::%s()" receives a stream of request messages, type it "iterable".', $parameter->name, $method->class, $method->name));
        }

        $messageClass = $requestStream->messageClass;
        if (!is_subclass_of($messageClass, Message::class)) {
            throw new InvalidArgumentException(sprintf('Class "%s" in "#[MapGrpcRequestStream]" of "%s::%s()" is not a protobuf message class.', $messageClass, $method->class, $method->name));
        }

        return $messageClass;
    }

    private function acceptsGenerator(\ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();
        if ($type === null) {
            return true;
        }

        if (!$type instanceof \ReflectionNamedType) {
            return false;
        }

        $typeName = $type->getName();

        return \in_array($typeName, self::REQUEST_STREAM_TYPES, true);
    }

    private function takesCall(\ReflectionMethod $method): bool
    {
        $secondParameter = $method->getParameters()[1] ?? null;
        $type = $secondParameter?->getType();
        $memberTypes = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];

        foreach ($memberTypes as $memberType) {
            if (!$memberType instanceof \ReflectionNamedType) {
                return false;
            }

            $isCallType = is_a($memberType->getName(), Call::class, true);
            if (!$isCallType) {
                return false;
            }
        }

        return true;
    }
}
