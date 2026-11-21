<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Invoker;

use WPLokerBJM\Core\Container\Support\WPHooks\Provider\CallableHookParams;

/**
 * Hook-fire argument shaping for one invoker.
 *
 * Owns the handler's declared parameter names/variadic descriptor and the
 * action/filter pass-through rule, keeping that logic out of the execution
 * pipeline.
 */
final readonly class HookArgumentBag
{
    /**
     * @param list<CallableHookParams|string> $hookArgNames
     * @param 'action'|'filter' $type
     */
    public function __construct(
        private array $hookArgNames,
        private string $type,
    ) {}

    /**
     * Build named hook arguments referencing elements of $args for executeIf
     * parameter resolution.
     *
     * @param array<int, mixed> $args
     * @return array<string, mixed>
     */
    public function named(array &$args): array
    {
        $names = $this->hookArgNames;
        if ($names === [] || $args === []) {
            return [];
        }

        if (\is_string($names[0])) {
            /** @var list<string> $paramNames */
            $paramNames = $names;

            return $this->mapPositionalByRef($paramNames, $args);
        }

        /** @var list<string> $paramNames */
        $paramNames = \array_map(
            static fn(CallableHookParams $p): string => $p->name,
            $names,
        );

        $last = $names[\count($names) - 1];

        // Variadic is always the LAST parameter: forward the whole remainder
        // truthfully under its name — the caller decides what to do with it.
        if ($last->isVariadic) {
            $headCount = \count($paramNames) - 1;
            $headNames = \array_slice($paramNames, 0, $headCount);
            $named = $this->mapPositionalByRef($headNames, $args);

            $variadic = [];
            $totalArgs = \count($args);
            for ($i = $headCount; $i < $totalArgs; $i++) {
                $variadic[] =& $args[$i];
            }

            $named[$last->name] = $variadic;
            unset($variadic);

            return $named;
        }

        return $this->mapPositionalByRef($paramNames, $args);
    }

    /**
     * The handler's variadic hook-argument name (plan-B descriptor form only).
     */
    public function variadicName(): ?string
    {
        $names = $this->hookArgNames;
        if ($names === [] || \is_string($names[0])) {
            return null;
        }

        $last = $names[\count($names) - 1];

        if (!($last->isVariadic ?? false)) {
            return null;
        }

        return $last->name;
    }

    /**
     * Value a filter must pass through (null for actions) when the handler or
     * its gate fails.
     *
     * @param array<int, mixed> $args
     */
    public function passthrough(array $args): mixed
    {
        return $this->type === 'filter' && \array_key_exists(0, $args) ? $args[0] : null;
    }

    /**
     * @param list<string> $paramNames
     * @param array<int, mixed> $args
     * @return array<string, mixed>
     */
    private function mapPositionalByRef(array $paramNames, array &$args): array
    {
        $named = [];

        foreach ($paramNames as $index => $paramName) {
            if (!\array_key_exists($index, $args)) {
                break;
            }

            $named[$paramName] =& $args[$index];
        }

        return $named;
    }
}