<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Trait;

use ReflectionFunction;
use WPLokerBJM\Core\Container\Support\WPHooks\Abstract\ModuleHookMetadata;
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\{HookLoggerInterface, NullHookLogger};

/**
 * Shared callable → `[class, member]` target resolution.
 *
 * Handles every callable shape a hook registration can expose:
 *
 *  - array callables `[$object|class-string, 'member']`;
 *  - `'Class::method'` strings (static fallback, `__invoke` when omitted);
 *  - invokable objects — including anonymous classes and
 *    {@see ModuleHookMetadata} hosts;
 *  - closures — first-class callables and PHP 8.4 property-hook accessor
 *    closures (`{closure:FQCN::$propertyName::get():line}`).
 *
 * The container registry consumes the stable `[class-string, member]` pair for
 * index lookups; the runtime registry maps the same members onto a live
 * instance. Anonymous classes that do not extend `ModuleHookMetadata`
 * fall back to a bounded call-stack walk to find the owning property.
 *
 * @phpstan-import-type HookTargetResolve from \WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\ContainerRegistryDeferredHookManager
 * @internal
 */
trait HookTargetResolverTrait
{

    /**
     * Extract the property name from a PHP 8.4 property-hook accessor closure.
     *
     * Reflection names those closures `{closure:FQCN::$propertyName::get():line}`.
     *
     * @param string $name Reflection name of the closure.
     * @return string|null Property name, or null when the closure is not a property-hook accessor.
     */
    protected function parsePropertyHookMemberName(string $name): ?string
    {
        $start = strpos($name, '::$');
        if ($start === false) {
            return null;
        }

        $start += 3;
        $end = strpos($name, '::', $start);
        if ($end === false) {
            return null;
        }

        $memberName = substr($name, $start, $end - $start);

        return $memberName !== '' ? $memberName : null;
    }
}
