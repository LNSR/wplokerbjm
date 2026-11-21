<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\InstanceDiscovery;

use ClassTarget;
use Brick\VarExporter\VarExporter;
use CallableResult;
use Closure;
use CompiledPlan;
use Exception;
use FactoryClosure;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;
use TCacheKey;
use TScopeAccessCallableResolver;
use WPLokerBJM\Core\Container\Attributes\Action;
use WPLokerBJM\Core\Container\Attributes\Inject;
use WPLokerBJM\Core\Container\Support\InstanceDiscovery\Abstract\AsInnerClass;
use WPLokerBJM\Shared\Log\Logger;

/**
 * Compiles and applies property injection plans for child objects.
 *
 * Reflection is used only when a plan is missing. The runtime path resolves
 * the already-compiled entries and reuses a closure bound to the child class scope to write private and protected members.
 * @template TClass of AsInnerClass
 * @phpstan-type ClassTarget TClass
 * @phpstan-type CompiledPlan array{properties: array<string, InjectionEntryDTO>}
 * @phpstan-type TSetterClosure Closure(ContainerInterface, ClassTarget, CompiledPlan['properties']): void
 */
class DependencyInjector
{
    /**
     * @var array<string, TSetterClosure>
     */
    public protected(set) array $cachedSetterClosure = [];
    public const INJECT_ON = 'wplokerbjm_inject_on';
    /** @var \WeakMap<AsInnerClass, int> */
    private \WeakMap $isInjecting; // prevent re-entrancy

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ScopeAccessFactory $scopeAccessFactory,
        private readonly PlanCache $planCache,
        private readonly PlanCompiler $planCompiler,
    ) {
        $this->isInjecting = new \WeakMap();
    }

    /**
     * Inject all #[Inject] properties on an existing child object.
     * @param ClassTarget $target
     * @return ClassTarget The same target, for fluent usage.
     * @throws InvalidArgumentException When the target or injection shape is invalid.
     */
    #[Action(self::INJECT_ON, 10, 1)]
    public function injectOn(AsInnerClass $target, bool $forceNoCache = false): AsInnerClass
    {
        if (isset($this->isInjecting[$target]) && $this->isInjecting[$target] >= 1) return $target;
        try {
            $this->isInjecting[$target] = ($this->isInjecting[$target] ?? 0) + 1;
            $this->assertTarget($target);
            $cacheKey = $target->ownershipPath;
            $plan = $this->getOrCompilePlan($cacheKey, $target, $forceNoCache);
            if ($plan['properties'] === [])
                return $target;
            $setterKey = $cacheKey . "\0" . $target::class;
            $setter = $this->cachedSetterClosure[$setterKey] ??= ($this->scopeAccessFactory->createSetter)($target::class);

            $setter($this->container, $target, $plan['properties']);

            return $target;
        } finally {
            if (isset($this->isInjecting[$target])) $this->isInjecting[$target]--;
        }
    }

    /**
     * @param ClassTarget $target
     * @return CompiledPlan
     */
    private function getOrCompilePlan(string $cacheKey, AsInnerClass $target, bool $forceNoCache = false): array
    {
        $plans = $this->planCache->loadPlans();
        $cachedPlan = $plans[$cacheKey] ?? null;

        if (!$forceNoCache && $this->planCache->isUsablePlan($cachedPlan)) return $cachedPlan;

        $reflection = new ReflectionClass($target);
        $plan = $this->planCompiler->discoverPlan($reflection);
        $plans[$cacheKey] = $plan;
        if (!$forceNoCache) $this->planCache->writePlans($plans);
        return $plan;
    }
    /**
     * @param ClassTarget $target
     * @throws InvalidArgumentException
     * @return void
     */
    private function assertTarget(AsInnerClass $target): void
    {
        if ($target->identifier === '') {
            throw new InvalidArgumentException('A child injection target must have a non-empty identifier.');
        }
    }
}
/**
 * @internal
 * @phpstan-import-type CompiledPlan from DependencyInjector
 * @phpstan-import-type ClassTarget from DependencyInjector
 */
class PlanCompiler
{
    /**
     * @param ReflectionClass<ClassTarget> $reflection
     * @return CompiledPlan
     */
    public function discoverPlan(ReflectionClass $reflection): array
    {
        $properties = [];
        foreach ($reflection->getProperties() as $property) {
            $attributes = $property->getAttributes(Inject::class);
            if ($attributes === [])
                continue;

            $this->validateProperty($property);
            $properties[$property->getName()] = $this->resolveDependencyEntry($property, $attributes[0]->newInstance());
        }

        $this->validateNoInheritedPrivateInjectables($reflection);

        ksort($properties);

        return [
            'properties' => $properties,
        ];
    }

    /**
     * ReflectionClass::getProperties() hides private members declared by
     * ancestors, so inherited private #[Inject] properties are invisible to
     * plan discovery and would silently never be injected. Walk the ancestor
     * chain and reject them explicitly.
     *
     * @param ReflectionClass<ClassTarget> $reflection
     */
    private function validateNoInheritedPrivateInjectables(ReflectionClass $reflection): void
    {
        $ancestor = $reflection->getParentClass();
        while ($ancestor !== false) {
            foreach ($ancestor->getProperties() as $property) {
                if ($property->getAttributes(Inject::class) === [] || !$property->isPrivate())
                    continue;

                throw new InvalidArgumentException(
                    'Private injectable properties must be declared by the child class: ' . $property->getName() . '.',
                );
            }

            $ancestor = $ancestor->getParentClass();
        }
    }

    private function validateProperty(ReflectionProperty $property): void
    {
        if ($property->isStatic()) {
            throw new InvalidArgumentException('Static property injection is not supported: ' . $property->getName() . '.');
        }

        if ($property->isReadOnly()) {
            throw new InvalidArgumentException('Readonly property injection is not supported: ' . $property->getName() . '.');
        }

        if ($property->isVirtual()) {
            throw new InvalidArgumentException('Virtual property injection is not supported: ' . $property->getName() . '.');
        }
    }

    private function resolveDependencyEntry(ReflectionProperty $property, Inject $attribute): InjectionEntryDTO
    {

        if ($attribute->name !== null) {
            if (is_string($attribute->name)) {
                if ($attribute->name === '') {
                    throw new InvalidArgumentException(
                        'The #[Inject] entry for property ' . $property->getName() . ' must be a non-empty string.',
                    );
                }

                if ($attribute->lazy) {
                    throw new InvalidArgumentException(
                        'The #[Inject] lazy flag is only valid with an array callable [class, member]: ' . $property->getName() . '.',
                    );
                }

                return new InjectionEntryDTO($attribute->name);
            }

            if ($this->isCallableEntry($attribute->name)) {
                return $this->validateCallableEntry($property, $attribute);
            }

            throw new InvalidArgumentException(
                'The #[Inject] entry for property ' . $property->getName() . ' must be a non-empty string or an array callable [class, member].',
            );
        }

        $type = $property->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            throw new InvalidArgumentException(
                'Property ' . $property->getName() . ' needs a class/interface type or an explicit #[Inject] entry.',
            );
        }

        return new InjectionEntryDTO($type->getName());
    }
    /**
     * @param string|array $entry
     */
    private function isCallableEntry(string|array $entry): bool
    {
        return \is_array($entry)
            && \count($entry) === 2
            && isset($entry[0], $entry[1])
            && \is_string($entry[0]) && $entry[0] !== ''
            && \is_string($entry[1]) && $entry[1] !== '';
    }
    private function validateCallableEntry(ReflectionProperty $property, Inject $attribute): InjectionEntryDTO
    {
        $class = $attribute->name[0];
        $member = $attribute->name[1];

        if (!class_exists($class) && !interface_exists($class)) {
            throw new InvalidArgumentException(
                'The #[Inject] callable class ' . $class . ' for property ' . $property->getName() . ' does not exist.',
            );
        }

        if (method_exists($class, $member)) {
            $kind = 'method';
        } elseif (property_exists($class, $member)) {
            $kind = 'property';
        } else {
            throw new InvalidArgumentException(
                'The #[Inject] callable member ' . $class . '::' . $member . ' for property ' . $property->getName() . ' does not exist as a method or property.',
            );
        }

        if ($kind === 'property') {
            if ($attribute->lazy) {
                $this->validateLazyTarget($property);
                return new InjectionEntryDTO($class, $member, $kind, $attribute->lazy);
            }

            $this->validatePropertyTargetType($property, $class, $member);

            return new InjectionEntryDTO($class, $member, $kind, $attribute->lazy);
        }

        $reflectionMethod = new ReflectionMethod($class, $member);

        if ($attribute->lazy) {
            $this->validateLazyTarget($property);
        } else {
            $this->validateValueReturnType($property, $reflectionMethod);
        }

        return new InjectionEntryDTO($class, $member, $kind, $attribute->lazy);
    }

    private function validateLazyTarget(ReflectionProperty $refProperty)
    {
        $type = $refProperty->getType();
        if (!$type instanceof ReflectionNamedType || $type->getName() !== \Closure::class) {
            throw new InvalidArgumentException(
                'Lazy callable injection requires a \\Closure-typed property: ' . $refProperty->getName() . '.',
            );
        }
    }

    /**
     * Property callables fetch the child property value, so the child
     * property's declared type must be assignable to the target property's
     * declared type. Untyped sides cannot be validated statically and are
     * allowed.
     */
    private function validatePropertyTargetType(ReflectionProperty $property, string $class, string $member): void
    {
        $targetType = $property->getType();
        if ($targetType === null) {
            return;
        }

        $childProperty = new ReflectionProperty($class, $member);
        $childType = $childProperty->getType();
        if ($childType === null) {
            return;
        }

        $sourceLabel = $class . '::$' . $member;

        if ($childType instanceof ReflectionNamedType) {
            $this->assertNamedTypeAssignable($childType, $targetType, $property, $sourceLabel);

            return;
        }

        if ($childType instanceof ReflectionUnionType) {
            foreach ($childType->getTypes() as $memberType) {
                if ($memberType instanceof ReflectionNamedType) {
                    $this->assertNamedTypeAssignable($memberType, $targetType, $property, $sourceLabel);
                }
            }
        }
        // intersection and other shapes: allow (cannot validate statically)
    }

    /**
     * Value injection calls the method with no arguments, so the method must
     * accept zero required parameters and its return type must be assignable
     * to the property's declared type.
     */
    private function validateValueReturnType(ReflectionProperty $property, ReflectionMethod $method): void
    {
        if ($method->getNumberOfRequiredParameters() > 0) {
            throw new InvalidArgumentException(
                'Value injection requires a zero-argument method: ' . $method->getName() . ' for property ' . $property->getName() . '.',
            );
        }

        $returnType = $method->getReturnType();
        if ($returnType === null) {
            return; // untyped method — cannot validate statically
        }

        if ($returnType instanceof ReflectionNamedType && in_array($returnType->getName(), ['void', 'never'], true)) {
            throw new InvalidArgumentException(
                'Cannot inject the void/never return of ' . $method->getName() . ' into property ' . $property->getName() . '.',
            );
        }

        $propertyType = $property->getType();
        if ($propertyType === null) {
            throw new InvalidArgumentException(
                'Value injection requires a typed property: ' . $property->getName() . '.',
            );
        }

        if ($returnType instanceof ReflectionNamedType) {
            $this->assertNamedTypeAssignable($returnType, $propertyType, $property, 'return type of ' . $method->getName());

            return;
        }

        if ($returnType instanceof ReflectionUnionType) {
            foreach ($returnType->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType) {
                    $this->assertNamedTypeAssignable($member, $propertyType, $property, 'return type of ' . $method->getName());
                }
            }
        }
        // intersection and other shapes: allow (cannot validate statically)
    }

    private function assertNamedTypeAssignable(
        ReflectionNamedType $source,
        ReflectionType $target,
        ReflectionProperty $property,
        string $sourceLabel,
    ): void {
        if ($source->allowsNull() && !$target->allowsNull()) {
            throw new InvalidArgumentException(
                'Nullable ' . $sourceLabel . ' requires a nullable property: ' . $property->getName() . '.',
            );
        }

        if (!$this->isAssignable($source, $target)) {
            throw new InvalidArgumentException(
                'Type ' . $source->getName() . ' of ' . $sourceLabel . ' does not match property type ' . $property->getName() . '.',
            );
        }
    }

    private function isAssignable(ReflectionNamedType $source, ReflectionType $target): bool
    {
        if ($target instanceof ReflectionNamedType) {
            $targetName = $target->getName();
            if ($targetName === 'mixed') {
                return true;
            }
            if ($source->getName() === $targetName) {
                return true;
            }
            if ($targetName === 'object' && !$source->isBuiltin()) {
                return true;
            }
            if ($source->getName() === 'array' && $targetName === 'iterable') {
                return true;
            }
            if (!$source->isBuiltin() && !$target->isBuiltin()) {
                return is_a($source->getName(), $targetName, true);
            }

            return false;
        }

        if ($target instanceof ReflectionUnionType) {
            foreach ($target->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && $this->isAssignable($source, $member)) {
                    return true;
                }
            }

            return false;
        }

        if ($target instanceof ReflectionIntersectionType) {
            foreach ($target->getTypes() as $member) {
                if (!$this->isAssignable($source, $member)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }
}
/**
 * @internal
 * @phpstan-import-type CompiledPlan from DependencyInjector
 * @phpstan-import-type ClassTarget from DependencyInjector
 * @template TCacheKey of string
 * @phpstan-type CompiledPlans array<TCacheKey, CompiledPlan>
 */
class PlanCache
{
    /** @var CompiledPlans */
    public private(set) array $compiledPlans = [];
    public private(set) bool $isDirty = false;

    public function __construct(
        public private(set) string $cacheLocation,
        public private(set) bool $forceNoCache = false
    ) {}

    public function __destruct()
    {
        try {
            if (!$this->isDirty || $this->forceNoCache) return;

            $this->flushPlansToCache();
        } catch (\Throwable $e) {
            Logger::error(__METHOD__, "Unable to write dependency injector cache", [
                'message' => $e->getMessage(),
                'stack_trace' => $e->getTraceAsString()
            ]);
        } finally {
            Logger::flush();
        }
    }

    public function clearCachedPlans(): void
    {
        if (!empty($this->cacheLocation) && file_exists($this->cacheLocation)) {
            unlink($this->cacheLocation);
        }

        $this->compiledPlans = [];
    }
    /**
     * @return CompiledPlans
     */
    public function loadPlans(): array
    {
        if ($this->compiledPlans !== []) {
            return $this->compiledPlans;
        }

        if (!is_file($this->cacheLocation)) {
            return $this->compiledPlans = [];
        }

        $plans = require $this->cacheLocation;
        if (!is_array($plans)) {
            throw new RuntimeException('Dependency injector cache must return an array.');
        }
        return $this->compiledPlans = $plans;
    }

    /**
     * @param CompiledPlan $plan
     */
    public function isUsablePlan(?array $plan): bool
    {
        if (!is_array($plan) || !isset($plan['properties']) || !is_array($plan['properties'])) {
            return false;
        }

        foreach ($plan['properties'] as $property => $entry) {
            if (!is_string($property) || !$entry instanceof InjectionEntryDTO || !$this->isUsableEntry($entry)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param CompiledPlans $plans
     */
    public function writePlans(array $plans): void
    {
        $directory = dirname($this->cacheLocation);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create dependency injector cache directory: ' . $directory . '.');
        }

        if (!is_writable($directory)) {
            throw new RuntimeException('Dependency injector cache directory is not writable: ' . $directory . '.');
        }
        $this->compiledPlans = $plans;
        $this->isDirty = true;
    }

    private function flushPlansToCache(): void
    {
        $directory = dirname($this->cacheLocation);
        $content = "<?php\n\ndeclare(strict_types=1);\n // Generated at " . date('Y-m-d H:i:s') . "\n" . VarExporter::export(
            $this->compiledPlans,
            VarExporter::ADD_RETURN | VarExporter::ADD_TYPE_HINTS | VarExporter::CLOSURE_SNAPSHOT_USES,
        );
        $temporaryFile = tempnam($directory, '.DependencyInjectorCache.');
        if ($temporaryFile === false || file_put_contents($temporaryFile, $content, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write dependency injector cache: ' . $this->cacheLocation . '.');
        }

        if (!rename($temporaryFile, $this->cacheLocation)) {
            @unlink($temporaryFile);
            throw new RuntimeException('Unable to replace dependency injector cache: ' . $this->cacheLocation . '.');
        }
    }

    private function isUsableEntry(InjectionEntryDTO $entry): bool
    {
        // Ordinary type-based or explicit service-name injection.
        if ($entry->member === null && $entry->kind === null && $entry->lazy === null && isset($entry->class)) {
            return true;
        }

        // Callable property/method injection.
        return $this->isCallablePlanEntry($entry);
    }

    private function isCallablePlanEntry(InjectionEntryDTO $entry): bool
    {
        return isset($entry->class, $entry->member, $entry->kind, $entry->lazy)
            && \is_string($entry->class) && $entry->class !== ''
            && \is_string($entry->member) && $entry->member !== ''
            && \in_array($entry->kind, ['method', 'property'], true)
            && \is_bool($entry->lazy);
    }
}
/**
 * @internal
 * @phpstan-import-type TSetterClosure from DependencyInjector
 * @phpstan-import-type CompiledPlan from DependencyInjector
 * @phpstan-import-type ClassTarget from DependencyInjector
 * @template CallableResult
 * @phpstan-type TFactoryClosure Closure(ContainerInterface, InjectionEntryDTO): CallableResult
 * @phpstan-type TScopeAccessCallableResolver Closure(ContainerInterface, InjectionEntryDTO): CallableResult
 */
class ScopeAccessFactory
{

    /** 
     * Resolve an array callable [class, member] into either the member's
     * value (property kind), the method's return value (lazy: false), or a
     * closure bound to the owning instance scope (lazy: true), so private
     * and protected members stay accessible.
     * 
     * @var TScopeAccessCallableResolver
     */
    private ?Closure $callableResolver = null {
        get {
            return $this->callableResolver ??= static function (ContainerInterface $c, InjectionEntryDTO $entry): mixed {
                /** @var array<string, TFactoryClosure> $closureFactoriesCache */
                static $closureFactoriesCache = [];

                /** @var Closure(InjectionEntryDTO): TFactoryClosure */
                static $templateFactory = static function (InjectionEntryDTO $entry): Closure {
                    static $property;
                    static $propertyLazy;
                    static $method;
                    static $methodLazy;

                    try {
                        /** @var TFactoryClosure $factory */
                        $factory = Closure::bind(
                            match ($entry->kind) {
                                'property' => $entry->lazy
                                    ? $propertyLazy ??= static fn(ContainerInterface $c, InjectionEntryDTO $entry): Closure => static fn(): mixed => $c->get($entry->class)->{$entry->member}
                                    : $property ??= static fn(ContainerInterface $c, InjectionEntryDTO $entry): mixed => $c->get($entry->class)->{$entry->member},
                                'method' => $entry->lazy
                                    //** no FCC, FCC Break lazy */
                                    ? $methodLazy ??= static fn(ContainerInterface $c, InjectionEntryDTO $entry): Closure => static fn(...$args): mixed => $c->get($entry->class)->{$entry->member}(...$args)
                                    : $method ??= static fn(ContainerInterface $c, InjectionEntryDTO $entry): mixed => $c->get($entry->class)->{$entry->member}(),
                            },
                            null,
                            $entry->class,
                        );

                        return $factory;
                    } catch (\Throwable $e) {
                        throw new RuntimeException('Unable to bind callable factory for ' . $entry->class . '::' . $entry->member . '.');
                    }
                };

                $factoryKey = $entry->class . '->' . $entry->member . '#' . $entry->kind . ($entry->lazy ? '#lazy' : '#value');
                $factory = $closureFactoriesCache[$factoryKey] ??= $templateFactory($entry);

                return $factory($c, $entry);
            };
        }
    }

    /**
     * @param class-string $scopeClass
     * @throws RuntimeException
     * @see ScopeAccessFactory::$callableResolver for Closure's parameters shape
     * @return TSetterClosure
     */
    public private(set) ?Closure $createSetter = null {
        get {
            if ($this->createSetter !== null) return $this->createSetter;
            $resolver = $this->callableResolver;
            return $this->createSetter ??= static function (string $scopeClass) use ($resolver): Closure {
                /**
                 * Prevent needlessly creation of Closure
                 * @var TSetterClosure 
                 * @param CompiledPlan['properties'] $properties
                 */
                static $setterTemplateClosure = static function (ContainerInterface $c, AsInnerClass $target, array $properties) use ($resolver): void {
                    foreach ($properties as $property => $entry) {
                        $target->{$property} = $entry->kind !== null
                            ? $resolver($c, $entry)
                            : $c->get($entry->class);
                    }
                };

                try {
                    $setter = Closure::bind(
                        $setterTemplateClosure,
                        null,
                        $scopeClass,
                    );
                    return $setter;
                } catch (\Throwable $e) {
                    throw new RuntimeException('Unable to bind the dependency injector to the child class scope.');
                }
            };
        }
    }
}
