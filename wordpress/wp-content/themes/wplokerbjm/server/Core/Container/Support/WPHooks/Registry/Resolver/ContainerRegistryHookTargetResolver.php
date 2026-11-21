<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Registry\Resolver;

use WPLokerBJM\Core\Container\Support\WPHooks\Logger\{HookLoggerInterface, NullHookLogger};
use WPLokerBJM\Core\Container\Support\WPHooks\Trait\HookTargetResolverTrait;

/**
 * Resolves any callable hook target to a stable `[class-string, member]` pair
 * for the container registry.
 *
 * All callable shapes (array, `Class::method` string, invokable objects,
 * anonymous classes, first-class callables and PHP 8.4 property-hook
 * closures) are handled by {@see HookTargetResolverTrait}; the runtime
 * registry shares the same rules.
 *
 * @internal not for use beyond \WPLokerBJM\Core\Container\Support\WPHooks\Registry\
 * @phpstan-import-type HookTargetResolve from \WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\ContainerRegistryDeferredHookManager
 */
class ContainerRegistryHookTargetResolver
{
    use HookTargetResolverTrait;
    /**
     * Per-request cache of resolved callable → `[FQCN, memberName]`.
     *
     * WeakMap automatically drops entries when their key (the callable
     * object) is garbage-collected, avoiding memory leaks.
     *
     * @var \WeakMap<object, array{class-string, callable-string}>
     */
    private \WeakMap $callableTargetCache;

    public function __construct(protected readonly HookLoggerInterface $logger = new NullHookLogger())
    {
        $this->callableTargetCache = new \WeakMap();
    }

    /**
     * @param HookTargetResolve $target
     * @return array{class-string, callable-string}
     */
    public function resolve(object|callable|array|string $target): array
    {
        if (is_object($target) && isset($this->callableTargetCache[$target])) {
            return $this->callableTargetCache[$target];
        }

        $result = $this->doResolveCallableTarget($target);

        if (is_object($target)) {
            $this->callableTargetCache[$target] = $result;
        }

        return $result;
    }

    /**
     * @param HookTargetResolve $target
     * @return array{class-string, callable-string}
     */
    private function doResolveCallableTarget(object|callable|array|string $target): array
    {
        // 1. Array [$object, 'memberName'] — fast path
        if (is_array($target)) {
            if (is_object($target[0])) {
                return [get_class($target[0]), $target[1]];
            } elseif (is_string($target[0])) {
                return [$target[0], $target[1]];
            }
        }

        // 2. String 'Class::method' — static fallback
        if (is_string($target)) {
            $parts = explode('::', $target, 2);
            return [$parts[0], $parts[1] ?? '__invoke'];
        }

        // 3. Invokable Object Instance (anonymous class from a property)
        if (!$target instanceof \Closure && is_object($target) && is_callable($target)) {
            return [$target::class, '__invoke'];
        }

        // 4. Closure (First-class callable or PHP 8.4 property hook accessor)
        /** @var \Closure $target */
        $ref = new \ReflectionFunction($target);
        $calledClass = $ref->getClosureThis() ?? $ref->getClosureScopeClass()?->getName() ?? null;
        if ($calledClass === null) {
            throw new \RuntimeException('Unable to resolve hook target for function ' . $ref->getName());
        }

        $name = $ref->getName();
        $calledClass = \is_object($calledClass) ? \get_class($calledClass) : $calledClass;

        // Standard Instance Method ($service->method(...)) from FCC
        if (!str_contains($name, '{closure')) {
            return [$calledClass, $name];
        }

        // PHP 8.4 Property Hook Anonymous Closure ("{closure:FQCN::$propertyName::get():line}")
        $memberName = $this->parsePropertyHookMemberName($name);
        if ($memberName !== null) {
            return [$calledClass, $memberName];
        }

        throw new \InvalidArgumentException('Unable to resolve hook target for class ' . $calledClass . '.');
    }
}
