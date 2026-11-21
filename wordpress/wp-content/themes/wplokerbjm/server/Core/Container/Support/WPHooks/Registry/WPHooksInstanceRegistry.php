<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Registry;

use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use Brick\VarExporter\VarExporter;
use WPLokerBJM\Core\Container\Support\WPHooks\Attributes\WPHooksScannerPolicy;
use WPLokerBJM\Core\Container\Support\WPHooks\Debug\{RemovalTrace, WPHooksBacktrace};
use WPLokerBJM\Core\Container\Support\WPHooks\Registrations\HookKey;
use WPLokerBJM\Core\Container\Support\WPHooks\Invoker\HookInvoker;
use WPLokerBJM\Core\Container\Support\WPHooks\Janitor\QueuedHooksCleaner;
use WPLokerBJM\Core\Container\Support\WPHooks\Provider\WPHookPlanProvider;
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\{HookLoggerInterface, NullHookLogger};
use WPLokerBJM\Core\Container\Support\WPHooks\Utilities\{HookPattern, HookTagUtilities};
use WPLokerBJM\Core\Container\Attributes\{Action, Filter};
use WPLokerBJM\Core\Container\Support\WPHooks\Abstract\ModuleHookMetadata;
use WPLokerBJM\Core\Container\Support\WPHooks\Trait\{DeferredHooksTrait, HookScannerTrait};
use WPLokerBJM\Core\Container\Support\WPHooks\Indexers\EntriesIndexer;
use WPLokerBJM\Shared\Utilities\SharedUtils;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Resolver\InstanceRegistryRuntimeHookResolver;
use WPLokerBJM\Core\Container\Support\WPHooks\Registrations\InstanceHookMetadata;
use WPLokerBJM\Core\Container\Support\WPHooks\Exceptions\NonNullableSelfParameterException;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Handlers\RuntimeRegistryHandlerEntry;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\{InstanceRegistryDeferredHookManager};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Handlers\DeferredHookEntryHandler;
use WeakReference;

/**
 *  @example on Property Hook:
 * ```php
 *  class Service {
 *   private ?ModuleHookMetadata $service { get =>$this->service ??= new class(__CLASS__, __PROPERTY__, $this->registry, $this->service) extends ModuleHookMetadata {
 *       public function __construct(
 *           string $outerClass,
 *           string $identifier,
 *           private WPHooksInstanceRegistry $registry,
 *           private ?self &$outerSelfRef
 *       ) {
 *           parent::__construct($outerClass,$identifier); 
 *           $registry->registerHooksOn($this); // register
 *           \do_action(WPHooksInstanceRegistry::REGISTER_HOOKS, $this); // via event bridge
 *           $registry->unregisterHooksOn($this); // unregister
 *           \do_action(WPHooksInstanceRegistry::UNREGISTER_HOOKS, $this); // via event bridge
 *       }
 *       #[Filter(hook: 'init')]
 *       public function onInit(): void { ... }
 *      }
 *     
 *      public function releaseModule(): void {
 *          $this->outerSelfRef = null; // invalidate its own origin reference, make sure no **circular reference** so the instance can be GC-ed immediately.
 *      }
 *  } 
 * ```
 * 
 * Registry for runtime registration instance that ContainerRegistry couldn't satisfy;
 *! Hooks are instance-lifetime scoped: the registry keeps only a weak
 *! reference to the owner, so when the instance is garbage-collected the
 *! handler nukes itself from the pool and wp_filter (GC-aware auto-cleanup).
 *! The WPHookPlanProvider resolves closure parameters (hook args by name,
 *! then the container, then defaults) — similar semantics to the container
 *! registry besides `?self` parameter.
 *
 * - Usually for @see ModuleHookMetadata, but service container that want to register via this registry can mark themselves with @see WPHooksScannerPolicy to skip ContainerRegistry
 * @phpstan-type ActivateRuntimeEntry \Closure(DeferredHookEntryHandler): bool
 * @phpstan-type EntriesByInvoker \WeakMap<HookInvoker, WeakReference<RuntimeRegistryHandlerEntry>>
 */
class WPHooksInstanceRegistry
{
    use HookScannerTrait;

    public const REGISTER_HOOKS = 'wphooks_instance_register_runtime_hook';
    public const UNREGISTER_HOOKS = 'wphooks_instance_unregister_runtime_hook';
    public const UNREGISTER_BY_HOOK_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_by_hook_in_live_instance';
    public const UNREGISTER_BY_HOOK_PATTERN_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_by_hook_pattern_in_live_instance';
    public const UNREGISTER_BY_CLASS_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_by_class_in_live_instance';
    public const UNREGISTER_BY_TAGS_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_by_tags_in_live_instance';
    public const UNREGISTER_BY_TAG_PATTERN_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_by_tag_pattern_in_live_instance';
    public const UNREGISTER_DEFERRED_BY_HOOK_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_deferred_by_hook_in_live_instance';
    public const UNREGISTER_DEFERRED_BY_HOOK_PATTERN_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_deferred_by_hook_pattern_in_live_instance';
    public const UNREGISTER_DEFERRED_BY_TAGS_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_deferred_by_tags_in_live_instance';
    public const UNREGISTER_DEFERRED_BY_TAG_PATTERN_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_deferred_by_tag_pattern_in_live_instance';
    public const ACTIVATE_DEFERRED_BY_HOOK_IN_LIVE_INSTANCE = 'wphooks_instance_activate_deferred_by_hook_in_live_instance';
    public const ACTIVATE_DEFERRED_BY_HOOK_PATTERN_IN_LIVE_INSTANCE = 'wphooks_instance_activate_deferred_by_hook_pattern_in_live_instance';
    public const ACTIVATE_DEFERRED_BY_TAGS_IN_LIVE_INSTANCE = 'wphooks_instance_activate_deferred_by_tags_in_live_instance';
    public const ACTIVATE_DEFERRED_BY_TAG_PATTERN_IN_LIVE_INSTANCE = 'wphooks_instance_activate_deferred_by_tag_pattern_in_live_instance';
    public const UNREGISTER_BY_CALLABLE_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_by_callable_in_live_instance';
    public const UNREGISTER_DEFERRED_BY_CALLABLE_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_deferred_by_callable_in_live_instance';
    public const ACTIVATE_DEFERRED_BY_CALLABLE_IN_LIVE_INSTANCE = 'wphooks_instance_activate_deferred_by_callable_in_live_instance';
    public const UNREGISTER_DEFERRED_BY_CLASS_IN_LIVE_INSTANCE = 'wphooks_instance_unregister_deferred_by_class_in_live_instance';
    public const ACTIVATE_DEFERRED_BY_CLASS_IN_LIVE_INSTANCE = 'wphooks_instance_activate_deferred_by_class_in_live_instance';

    /**
     * Raw control-plane bridge: event name → registry method.
     *
     * Every runtime API method is listed — including REGISTER_HOOKS — so the
     * optional raw bridge is a complete standalone registration path. In
     * production the same listeners come from the `#[Filter]` attributes,
     * registered by the container scan, and this bridge is not booted.
     *
     * Selectors that take `($instance, $selector)` register with two accepted
     * arguments; see {@see self::EVENT_BRIDGE_ACCEPTED_ARGS}.
     *
     * @var array<string, non-empty-string>
     */
    public const EVENT_BRIDGE_HOOKS = [
        self::REGISTER_HOOKS => 'registerHooksOn',
        self::UNREGISTER_HOOKS => 'unregisterHooksOn',
        self::UNREGISTER_BY_HOOK_IN_LIVE_INSTANCE => 'unregisterByHookInLiveInstance',
        self::UNREGISTER_BY_HOOK_PATTERN_IN_LIVE_INSTANCE => 'unregisterByHookPatternInLiveInstance',
        self::UNREGISTER_BY_CLASS_IN_LIVE_INSTANCE => 'unregisterByClassInLiveInstance',
        self::UNREGISTER_BY_TAGS_IN_LIVE_INSTANCE => 'unregisterByTagsInLiveInstance',
        self::UNREGISTER_BY_TAG_PATTERN_IN_LIVE_INSTANCE => 'unregisterByTagPatternInLiveInstance',
        self::UNREGISTER_DEFERRED_BY_HOOK_IN_LIVE_INSTANCE => 'unregisterDeferredByHookInLiveInstance',
        self::UNREGISTER_DEFERRED_BY_HOOK_PATTERN_IN_LIVE_INSTANCE => 'unregisterDeferredByHookPatternInLiveInstance',
        self::UNREGISTER_DEFERRED_BY_TAGS_IN_LIVE_INSTANCE => 'unregisterDeferredByTagsInLiveInstance',
        self::UNREGISTER_DEFERRED_BY_TAG_PATTERN_IN_LIVE_INSTANCE => 'unregisterDeferredByTagPatternInLiveInstance',
        self::ACTIVATE_DEFERRED_BY_HOOK_IN_LIVE_INSTANCE => 'activateDeferredByHookInLiveInstance',
        self::ACTIVATE_DEFERRED_BY_HOOK_PATTERN_IN_LIVE_INSTANCE => 'activateDeferredByHookPatternInLiveInstance',
        self::ACTIVATE_DEFERRED_BY_TAGS_IN_LIVE_INSTANCE => 'activateDeferredByTagsInLiveInstance',
        self::ACTIVATE_DEFERRED_BY_TAG_PATTERN_IN_LIVE_INSTANCE => 'activateDeferredByTagPatternInLiveInstance',
        self::UNREGISTER_BY_CALLABLE_IN_LIVE_INSTANCE => 'unregisterByCallableInLiveInstance',
        self::UNREGISTER_DEFERRED_BY_CALLABLE_IN_LIVE_INSTANCE => 'unregisterDeferredByCallableInLiveInstance',
        self::ACTIVATE_DEFERRED_BY_CALLABLE_IN_LIVE_INSTANCE => 'activateDeferredByCallableInLiveInstance',
        self::UNREGISTER_DEFERRED_BY_CLASS_IN_LIVE_INSTANCE => 'unregisterDeferredByClassInLiveInstance',
        self::ACTIVATE_DEFERRED_BY_CLASS_IN_LIVE_INSTANCE => 'activateDeferredByClassInLiveInstance',
    ];

    /**
     * Every registration — attribute-discovered — is owned by
     * exactly one object; unregisterHooksOn($owner) removes all of them at once.
     *
     * @var \WeakMap<object, list<RuntimeRegistryHandlerEntry>>
     */
    protected \WeakMap $weakRegistry;
    /** @var EntriesByInvoker */
    protected \WeakMap $entriesByInvokers;
    /**
     * Indirectly trigger our own __destruct when WP_Hook object were GC'ed
     * Scenario where 3rd party retain our handler's invoker refcount but not the WP_Hook object itself
     * When the value of this weakmap GC'ed it will trigger registry cleanup from __destruct.
     * Normally plugin may just do remove_all_*() instead bother searching our invoker in global.
     * @var \WeakMap<\WP_Hook, object>
     */
    protected \WeakMap $wpHookDestructCommand;
    protected bool $bridgeInitialized = false;

    /**
     * Ensures registerHooksOn() runs exactly once per object.
     *
     * @var \WeakMap<object, bool>
     */
    protected \WeakMap $scanned;
    /** @var WeakReference<static> */
    public protected(set) WeakReference $self { get => $this->self ??= \WeakReference::create($this); }

    public protected(set) bool $clearingAllBookkeeping = false;
    // prevent re-entrancy possibly triggered from side-effect like OnUnregisterDo or other event like __destruct from re-entering and scanning full-pool again
    public protected(set) int $reconciliationInProgress = 0;
    public protected(set) int $snapshotNamedHookCount = 0;
    public static bool $shutdownPhase = false;
    public static bool $shutdownFunctionRegistered = false;
    /** @var \WeakMap<object, int> */
    protected \WeakMap $registrationInProgress;
    /** @var \WeakMap<object, int> */
    protected \WeakMap $unregistrationInProgress;

    /**
     * @param WPHookPlanProvider $provider resolves closure parameters from the container
     */
    public function __construct(
        private InstanceRegistryDeferredHookManager $instanceRegistryDeferredHookManager,
        private WPHookPlanProvider $provider,
        private QueuedHooksCleaner $queuedHooksCleaner,
        private InstanceRegistryRuntimeHookResolver $runtimeResolver,
        public readonly WPHooksInstanceObjectCache $cache,
        private readonly HookLoggerInterface $logger = new NullHookLogger(),
    ) {
        $this->weakRegistry = new \WeakMap();
        $this->scanned = new \WeakMap();
        $this->entriesByInvokers = new \WeakMap();
        $this->registrationInProgress = new \WeakMap();
        $this->unregistrationInProgress = new \WeakMap();
        $this->wpHookDestructCommand = new \WeakMap();
        if (self::$shutdownFunctionRegistered) return;
        \register_shutdown_function(static fn() => self::$shutdownPhase = true);
        self::$shutdownFunctionRegistered = true;
    }

    /**
     * ! Resetting via dropping refCount registry to zero also work, zero refCount registry cause each entry run its own __destruct
     */
    public function releaseAllBookkeeping(): void
    {
        if ($this->clearingAllBookkeeping) return;
        $this->clearingAllBookkeeping = true;
        foreach ($this->weakRegistry as $owner => $entries) {
            $this->unregisterHooksOn($owner);
        }
        $this->weakRegistry = new \WeakMap();
        $this->scanned = new \WeakMap();
        $this->entriesByInvokers = new \WeakMap();
        $this->removeEventBridge();
        $this->instanceRegistryDeferredHookManager->releaseAllBookkeeping();
        $this->clearingAllBookkeeping = false;
        $this->updateSnapshotGlobalHookCount();
    }

    /**
     * - Reconcile bookkeeping by removing entries whose callback are no longer registered with WordPress.
     * - Check deferred registration its scheduler, deferred entry that still parked after its scheduler removed unexpectedly will be logged
     * * __destruct mechanism is deterministic for reactive registry reconciliation, but it failed if 3rd party still hold the invoker strongly(rare cases)
     * @template TReturn of object{liveRegistration:int, deferredRegistrationScheduler:int}
     * @param bool $fullPoolCheck Whether to perform a full pool check
     * @api
     * @return TReturn numbers of entry released from pool and deferred registration that removed unexpectedly
     */
    public function reconcileBookkeeping(bool $fullPoolCheck = false): object
    {
        global $wp_filter;
        $liveRegistration = 0;
        $deferredRegistrationScheduler = 0;
        /** @var TReturn $count */
        $count = new class($liveRegistration, $deferredRegistrationScheduler, $this->self) {
            /**
             * @param WeakReference<WPHooksInstanceRegistry> $registryRef
             */
            public function __construct(
                public private(set) int &$liveRegistration,
                public private(set) int &$deferredRegistrationScheduler,
                private WeakReference $registryRef
            ) {}

            public function __destruct()
            {
                $this->registryRef->get()?->updateSnapshotGlobalHookCount();
            }
        };

        /**
         * Reduce overhead by checking only when new named hook/new WP_HOOK object element added/removed
         * Heuristic but scale well when request have heavy hooks traffic
         */
        if ($this->clearingAllBookkeeping || $this->reconciliationInProgress > 0 || empty($this->weakRegistry)) return $count;
        if ((!$fullPoolCheck && $this->snapshotNamedHookCount === \count($wp_filter))) {
            return $count;
        }

        try {
            $this->reconciliationInProgress++;
            foreach ($this->weakRegistry as $entries) {
                foreach ($entries as $entry) {
                    if ($entry->hasCallbackRegisteredOnWordpress()) continue;
                    if (
                        $entry->handler !== null &&
                        ($entry->handler->isDestructed || $entry->releasedFromPool)
                    ) continue;
                    $this->logger->warning(__METHOD__, "Registration was removed unexpectedly without triggering invoker destruction and sentinels (3rd party may still hold them strongly)", [
                        'invokerLabel' => $entry->invokerLabel,
                        'fullPoolCheck' => $fullPoolCheck,
                        'snapshotNamedHookCount' => $this->snapshotNamedHookCount,
                        'globalWpFilterCount' => \count($wp_filter),
                        'registryHandlerCount' => \count($this->entriesByInvokers),
                        'current_hook_timeline' => \current_filter(),
                    ]);
                    $liveRegistration++;
                    $entry->releaseFromPool();
                }
            }
            $deferredRegistrationScheduler = $this->instanceRegistryDeferredHookManager->checkSchedulers();
            return $count;
        } finally {
            $this->reconciliationInProgress--;
        }
    }

    public function updateSnapshotGlobalHookCount(): void
    {
        global $wp_filter;
        $this->snapshotNamedHookCount = \count($wp_filter);
    }


    /**
     * Scan and register hooks on the given object instance.
     *
     * Non-static methods and properties annotated with #[Filter] or #[Filter]
     * are registered via add_action() / add_filter() immediately. Calling
     * this on an already-registered instance is a no-op.
     *
     * ```
     * !DO NOT DROP TEMPORAL OBJECT:
     * !WRONG
     * @example
     * ```php
     * $runtimeRegistry->registerHooksOn(new Something(...)); // immediately unregistered after scope exit
     * ```
     * *CORRECT
     * @example
     * ```php
     * $service = new class(...$args) {
     *     #[Filter(hook: 'init')]
     *     public function init(): void { ... }
     * }; // retain reference
     * $runtimeRegistry->registerHooksOn($service); // register hooks
     * ```
     * @api
     * @template TOwner
     * @param TOwner $instance An instantiated object with hook-annotated methods/properties.
     * @param bool $forceNoCache dynamic instance shape
     */
    #[Action(self::REGISTER_HOOKS, 10, 2)]
    public function registerHooksOn(object $instance, bool $forceNoCache = false): void
    {
        if (isset($this->scanned[$instance])) return;
        if (($this->registrationInProgress[$instance] ?? 0) > 0) {
            SharedUtils::isDevelopment() && $this->logger->warning(
                __METHOD__,
                "Re-entrancy detected on already registering instance (calling this method again on same instance), Ignoring extra call",
                [
                    'instanceType' => \get_debug_type($instance),
                    'forceNoCache' => $forceNoCache,
                    'backtrace' => WPHooksBacktrace::capture(),
                    'currentHookTimeline' => \current_filter()
                ]
            );
            return;
        }
        try {
            $this->registrationInProgress[$instance] = ($this->registrationInProgress[$instance] ?? 0) + 1;

            /** @var list<InstanceHookMetadata> $metadata */
            $metadata = [];
            /** @var RuntimeRegistryHandlerEntry[] $records */
            $records = [];
            /** @var array<string, int> $attributeOrdinals */
            $attributeOrdinals = [];
            $isModuleSite = $instance instanceof ModuleHookMetadata;
            $namedClass = !$isModuleSite && !\str_contains($instance::class, '@anonymous')
                ? $instance::class
                : null;
            $canCache = !$forceNoCache && ($isModuleSite || $namedClass !== null);

            if ($canCache) {
                $cached = $isModuleSite
                    ? $this->cache->get($instance->outerClassString, $instance->identifier)
                    : ($namedClass !== null ? $this->cache->getNamedClass($namedClass) : null);

                if ($cached !== null) {
                    $this->weakRegistry[$instance] = $this->registerCachedEntries($cached, $instance);
                    $this->scanned[$instance] = true;
                    return;
                }
            }

            $ref = new ReflectionClass($instance);

            $this->scanMethodHooks(
                $ref,
                function (\ReflectionMethod $method, Action|Filter $attr, string $visibility, string $type) use ($instance, &$records, &$metadata, $canCache, &$attributeOrdinals): void {
                    $targetName = $method->getName();
                    $ordinalKey = 'method:' . $targetName;
                    $attributeIndex = $attributeOrdinals[$ordinalKey] = ($attributeOrdinals[$ordinalKey] ?? -1) + 1;

                    $entryMeta = new InstanceHookMetadata(
                        hook: $attr->hook,
                        type: $type,
                        priority: $attr->priority,
                        acceptedArgs: $attr->acceptedArgs,
                        once: $attr->once,
                        deferRegister: $attr->deferRegister,
                        executeIf: $attr->executeIf,
                        executeIfParams: $this->provider->buildCallablePlan($attr->executeIf instanceof \Closure ? $attr->executeIf : null),
                        registerIf: $attr->registerIf,
                        registerIfParams: $this->provider->buildCallablePlan($attr->registerIf instanceof \Closure ? $attr->registerIf : null),
                        deferRegisterUntilHook: $attr->deferRegisterUntilHook,
                        deferRegisterUntilHookParams: $this->provider->buildCallablePlan($attr->deferRegisterUntilHook instanceof \Closure ? $attr->deferRegisterUntilHook : null),
                        hookParams: $this->provider->buildCallablePlan($attr->hook instanceof \Closure ? $attr->hook : null),
                        hookArgNames: $this->provider->buildCallablePlanFromReflector($method)['params'],
                        tags: $attr->tag instanceof \Closure ? [] : $attr->tag,
                        tagCallable: $attr->tag instanceof \Closure ? $attr->tag : null,
                        tagCallableParams: $this->provider->buildCallablePlan($attr->tag instanceof \Closure ? $attr->tag : null),
                        target: 'method',
                        targetName: $targetName,
                        visibility: $visibility,
                        onUnregisterDo: $attr->onUnregisterDo,
                        onUnregisterDoParams: $this->provider->buildCallablePlan($attr->onUnregisterDo instanceof \Closure ? $attr->onUnregisterDo : null),
                        debugDeferredRegistration: $attr->debugDeferredRegistration,
                        debugDeferredRegistrationParams: $this->provider->buildCallablePlan($attr->debugDeferredRegistration instanceof \Closure ? $attr->debugDeferredRegistration : null),
                        debugLiveRegistration: $attr->debugLiveRegistration,
                        debugLiveRegistrationParams: $this->provider->buildCallablePlan($attr->debugLiveRegistration instanceof \Closure ? $attr->debugLiveRegistration : null),
                        debugLiveUnregistration: $attr->debugLiveUnregistration,
                        debugLiveUnregistrationParams: $this->provider->buildCallablePlan($attr->debugLiveUnregistration instanceof \Closure ? $attr->debugLiveUnregistration : null),
                    );

                    if ($canCache) {
                        $metadata[] = $entryMeta;
                    }
                    $this->provider->assertNullableSelfClosures($entryMeta, $instance);
                    $this->processMetadataEntry($entryMeta, $instance, $attributeIndex, $records);
                }
            );

            $this->scanPropertyHooks(
                $ref,
                function (ReflectionProperty $property, Action|Filter $attr, string $visibility, string $type, string $target) use ($instance, &$records, &$metadata, $canCache, &$attributeOrdinals): void {
                    $targetName = $property->getName();
                    $ordinalKey = 'property:' . $targetName;
                    $attributeIndex = $attributeOrdinals[$ordinalKey] = ($attributeOrdinals[$ordinalKey] ?? -1) + 1;

                    $entryMeta = new InstanceHookMetadata(
                        hook: $attr->hook,
                        type: $type,
                        priority: $attr->priority,
                        acceptedArgs: $attr->acceptedArgs,
                        once: $attr->once,
                        deferRegister: $attr->deferRegister,
                        executeIf: $attr->executeIf,
                        executeIfParams: $this->provider->buildCallablePlan($attr->executeIf instanceof \Closure ? $attr->executeIf : null),
                        registerIf: $attr->registerIf,
                        registerIfParams: $this->provider->buildCallablePlan($attr->registerIf instanceof \Closure ? $attr->registerIf : null),
                        deferRegisterUntilHook: $attr->deferRegisterUntilHook,
                        deferRegisterUntilHookParams: $this->provider->buildCallablePlan($attr->deferRegisterUntilHook instanceof \Closure ? $attr->deferRegisterUntilHook : null),
                        hookParams: $this->provider->buildCallablePlan($attr->hook instanceof \Closure ? $attr->hook : null),
                        hookArgNames: $this->provider->extractPropertyCallablePlan($property, $instance)['params'],
                        tags: $attr->tag instanceof \Closure ? [] : $attr->tag,
                        tagCallable: $attr->tag instanceof \Closure ? $attr->tag : null,
                        tagCallableParams: $this->provider->buildCallablePlan($attr->tag instanceof \Closure ? $attr->tag : null),
                        target: $target,
                        targetName: $targetName,
                        visibility: $visibility,
                        onUnregisterDo: $attr->onUnregisterDo,
                        onUnregisterDoParams: $this->provider->buildCallablePlan($attr->onUnregisterDo instanceof \Closure ? $attr->onUnregisterDo : null),
                        debugDeferredRegistration: $attr->debugDeferredRegistration,
                        debugDeferredRegistrationParams: $this->provider->buildCallablePlan($attr->debugDeferredRegistration instanceof \Closure ? $attr->debugDeferredRegistration : null),
                        debugLiveRegistration: $attr->debugLiveRegistration,
                        debugLiveRegistrationParams: $this->provider->buildCallablePlan($attr->debugLiveRegistration instanceof \Closure ? $attr->debugLiveRegistration : null),
                        debugLiveUnregistration: $attr->debugLiveUnregistration,
                        debugLiveUnregistrationParams: $this->provider->buildCallablePlan($attr->debugLiveUnregistration instanceof \Closure ? $attr->debugLiveUnregistration : null),
                    );

                    if ($canCache) {
                        $metadata[] = $entryMeta;
                    }
                    $this->provider->assertNullableSelfClosures($entryMeta, $instance);
                    $this->processMetadataEntry($entryMeta, $instance, $attributeIndex, $records);
                }
            );

            $this->scanned[$instance] = true;
            $this->weakRegistry[$instance] = $records;

            if ($canCache && $metadata !== []) {
                if ($isModuleSite) {
                    $this->cache->set($instance->outerClassString, $instance->identifier, $metadata);
                } elseif ($namedClass !== null) {
                    $this->cache->setNamedClass($namedClass, $metadata);
                }
            }
        } finally {
            $this->registrationInProgress[$instance]--;
            $this->reconcileBookkeeping(false);
        }
    }
    /**
     * Remove all hooks previously registered for the given instance.
     *
     * Calls remove_action() / remove_filter() for each registered hook and
     * clears internal tracking. Calling this on an instance that was never
     * registered is a no-op.
     * @api
     * @template TReturn of object{
     *      liveRegistration:int,
     *      deferredRegistration:int
     * }
     * @param object|ModuleHookMetadata $instance The instance whose hooks should be removed.
     * @return TReturn
     */
    #[Filter(self::UNREGISTER_HOOKS)]
    public function unregisterHooksOn(object $instance): object
    {
        $deferredRegistration = 0;
        $liveRegistration = 0;
        /** @var TReturn $count */
        $count = new class($liveRegistration, $deferredRegistration, $this->self) {
            /**
             * @param WeakReference<WPHooksInstanceRegistry> $registryRef
             */
            public function __construct(
                public private(set) int &$liveRegistration,
                public private(set) int &$deferredRegistration,
                private WeakReference $registryRef
            ) {}

            public function __destruct()
            {
                $this->registryRef->get()?->reconcileBookkeeping(false);
            }
        };

        if (($this->unregistrationInProgress[$instance] ?? 0) > 0) {
            $this->logger->warning(__METHOD__, "Cannot unregister hooks on the same instance that is currently on the process of being wiped, try again later", [
                'instance' => \get_debug_type($instance),
                'backtrace' => WPHooksBacktrace::capture(),
                'currentHookTimeline' => \current_filter()
            ]);
            return $count;
        }

        if (($this->registrationInProgress[$instance] ?? 0) > 0) {
            $this->logger->warning(__METHOD__, "Cannot unregister hooks on the same instance that is currently on the process of being built, try again later", [
                'instance' => \get_debug_type($instance),
                'backtrace' => WPHooksBacktrace::capture(),
                'currentHookTimeline' => \current_filter()
            ]);
            return $count;
        }

        try {
            $this->unregistrationInProgress[$instance] = ($this->unregistrationInProgress[$instance] ?? 0) + 1;
            $deferredRegistration = (int) $this->instanceRegistryDeferredHookManager->unregisterInstanceClassDeferredEntries($instance);

            if (!isset($this->weakRegistry[$instance])) return $count;
            $records = $this->weakRegistry[$instance];
            foreach ($records as $idx => $record) {
                if ($record->releasedFromPool) continue;
                $record->releaseFromPool();
                unset($records[$idx]);
                $liveRegistration++;
            }

            unset($this->weakRegistry[$instance]);
            unset($this->scanned[$instance]);

            return $count;
        } finally {
            $this->unregistrationInProgress[$instance]--;
        }
    }

    /**
     * Activate every deferred registration owned by one live instance that
     * targets the given WordPress hook name.
     *
     * Scoped to the owner: sibling instances keep their matching deferred
     * entries parked. The `registerIf` gate is re-evaluated immediately
     * before activation, exactly like the instance/callable-scoped variants.
     *
     * @api
     * @param object $instance Live instance whose deferred registrations should activate.
     * @param string $hook WordPress hook name.
     * @return int Number of newly activated registrations.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_HOOK_IN_LIVE_INSTANCE, 10, 2)]
    public function activateDeferredByHookInLiveInstance(object $instance, string $hook): int
    {
        return $this->instanceRegistryDeferredHookManager->activateInstanceHookDeferredEntries(
            $instance,
            $hook,
            $this->activateRuntimeEntry,
        );
    }

    /**
     * Activate every deferred registration owned by one live instance whose
     * hook name matches the given wildcard pattern.
     *
     * Pattern rules come from {@see HookPattern}: exactly one trailing `*`
     * with a literal prefix of at least two characters.
     *
     * @api
     * @param object $instance Live instance whose deferred registrations should activate.
     * @param string $pattern Wildcard hook-name pattern.
     * @return int Number of newly activated registrations.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_HOOK_PATTERN_IN_LIVE_INSTANCE, 10, 2)]
    public function activateDeferredByHookPatternInLiveInstance(object $instance, string $pattern): int
    {
        return $this->instanceRegistryDeferredHookManager->activateInstanceHookPatternDeferredEntries(
            $instance,
            $pattern,
            $this->activateRuntimeEntry,
        );
    }

    /**
     * Activate every deferred registration owned by one live instance carrying
     * at least one of the supplied tags.
     *
     * Tag matching is OR; tags are normalized through {@see HookTagUtilities}.
     *
     * @api
     * @param object $instance Live instance whose deferred registrations should activate.
     * @param array<int, string|\BackedEnum> $tags Tag list.
     * @return int Number of newly activated registrations.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_TAGS_IN_LIVE_INSTANCE, 10, 2)]
    public function activateDeferredByTagsInLiveInstance(object $instance, array $tags): int
    {
        return $this->instanceRegistryDeferredHookManager->activateInstanceTagsDeferredEntries(
            $instance,
            $tags,
            $this->activateRuntimeEntry,
        );
    }

    /**
     * Activate every deferred registration owned by one live instance carrying
     * at least one tag matching any supplied wildcard pattern.
     *
     * @api
     * @param object $instance Live instance whose deferred registrations should activate.
     * @param array<int, string> $patterns Tag wildcard patterns.
     * @return int Number of newly activated registrations.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_TAG_PATTERN_IN_LIVE_INSTANCE, 10, 2)]
    public function activateDeferredByTagPatternInLiveInstance(object $instance, array $patterns): int
    {
        return $this->instanceRegistryDeferredHookManager->activateInstanceTagPatternDeferredEntries(
            $instance,
            $patterns,
            $this->activateRuntimeEntry,
        );
    }

    /**
     * Activate every deferred registration bound to one callable target of a
     * live instance (all priorities / attributes of that member).
     *
     * Mirrors {@see WPHooksContainerRegistry::activateDeferredByCallable()} on
     * the runtime path. Entries carrying `deferRegister` without a trigger sit
     * in the deferred pool until this call; entries with
     * `deferRegisterUntilHook` may also be activated early. The `registerIf`
     * gate is re-evaluated immediately before activation, so a rejecting gate
     * leaves the entry parked for a later attempt.
     *
     * @api
     * @param array{0: object, 1: string}|\Closure|object $target `[$instance, 'member']`,
     *        a first-class callable/property-hook closure bound to the live instance,
     *        or an invokable object (targets its `__invoke`).
     *
     * @example
     * ```php
     * $registry->activateDeferredByCallableInLiveInstance($this->onInit(...)); // FCC, resolver will normalize into [object, string] where object is owner and string is its member
     * $registry->activateDeferredByCallableInLiveInstance($this); // class its __invoke() itself
     * $registry->activateDeferredByCallableInLiveInstance([$this, 'invocableObject']); // invocable object via property slot
     * $registry->activateDeferredByCallableInLiveInstance([$this->instance, 'method']); // Array callable method
     * $propertyHook {
     *  get => $this->propertyHook ??= fn() => true; // resolver will get `{closure:FQCN::$member::get():line}`; MUST BE AN INSTANCE CLOSURE FOR DETECTING OWNER
     * }
     * $registry->activateDeferredByCallableInLiveInstance($this->propertyHook); // bounded instance closure to owner returned by PHP8.4 property-hook, resolver will try to reflect closure to get [owner its $this] and [property name] from **closure declared site**.
     * ```
     * @return int Number of newly activated registrations.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_CALLABLE_IN_LIVE_INSTANCE)]
    public function activateDeferredByCallableInLiveInstance(object|callable|array $target): int
    {
        [$instance, $targetName] = $this->runtimeResolver->resolveLiveCallableTarget($target);

        if ($instance === null || $targetName === null) {
            return 0;
        }

        return $this->instanceRegistryDeferredHookManager->activateInstanceCallableDeferredEntries(
            $instance,
            $targetName,
            $this->activateRuntimeEntry,
        );
    }

    /**
     * Activate every deferred registration owned by one live instance
     * (all members and priorities).
     *
     * Runtime "class scope" is the registration site of the given object:
     * ownership is per instance (`spl_object_id`), so sibling instances of the
     * same class stay deferred. `registerIf` is re-evaluated immediately
     * before each activation, exactly like the callable-scoped variant.
     *
     * @api
     * @param object $target Live instance whose deferred registrations should activate.
     * @return int Number of newly activated registrations.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_CLASS_IN_LIVE_INSTANCE)]
    public function activateDeferredByClassInLiveInstance(object $target): int
    {
        return $this->instanceRegistryDeferredHookManager->activateInstanceClassDeferredEntries(
            $target,
            $this->activateRuntimeEntry,
        );
    }

    /**
     * Remove every deferred registration owned by one live instance
     * (all members and priorities), keeping active registrations untouched.
     *
     * Use it when the instance scope must not activate later (runtime disable,
     * module teardown) without sweeping hooks that are already live.
     *
     * @api
     * @param object $target Live instance whose deferred registrations should be dropped.
     * @return int Number of removed deferred registrations.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_CLASS_IN_LIVE_INSTANCE)]
    public function unregisterDeferredByClassInLiveInstance(object $target): int
    {
        return $this->instanceRegistryDeferredHookManager->unregisterInstanceClassDeferredEntries($target);
    }

    /**
     * Remove every deferred registration owned by one live instance that
     * targets the given WordPress hook name, keeping active registrations
     * untouched.
     *
     * Only touches the deferred pool: already-active hooks stay live. Use
     * {@see self::unregisterByHookInLiveInstance()} for the active pool.
     *
     * @api
     * @param object $instance Live instance whose deferred registrations should be dropped.
     * @param string $hook WordPress hook name.
     * @return int Number of removed deferred registrations.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_HOOK_IN_LIVE_INSTANCE, 10, 2)]
    public function unregisterDeferredByHookInLiveInstance(object $instance, string $hook): int
    {
        return $this->instanceRegistryDeferredHookManager->unregisterInstanceHookDeferredEntries(
            $instance,
            $hook,
        );
    }

    /**
     * Remove every deferred registration owned by one live instance whose
     * hook name matches the given wildcard pattern, keeping active
     * registrations untouched.
     *
     * @api
     * @param object $instance Live instance whose deferred registrations should be dropped.
     * @param string $pattern Wildcard hook-name pattern.
     * @return int Number of removed deferred registrations.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_HOOK_PATTERN_IN_LIVE_INSTANCE, 10, 2)]
    public function unregisterDeferredByHookPatternInLiveInstance(object $instance, string $pattern): int
    {
        return $this->instanceRegistryDeferredHookManager->unregisterInstanceHookPatternDeferredEntries(
            $instance,
            $pattern,
        );
    }

    /**
     * Remove every deferred registration owned by one live instance carrying
     * at least one of the supplied tags, keeping active registrations
     * untouched.
     *
     * @api
     * @param object $instance Live instance whose deferred registrations should be dropped.
     * @param array<int, string|\BackedEnum> $tags Tag list.
     * @return int Number of removed deferred registrations.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_TAGS_IN_LIVE_INSTANCE, 10, 2)]
    public function unregisterDeferredByTagsInLiveInstance(object $instance, array $tags): int
    {
        return $this->instanceRegistryDeferredHookManager->unregisterInstanceTagsDeferredEntries(
            $instance,
            $tags,
        );
    }

    /**
     * Remove every deferred registration owned by one live instance carrying
     * at least one tag matching any supplied wildcard pattern.
     *
     * @api
     * @param object $instance Live instance whose deferred registrations should be dropped.
     * @param array<int, string> $patterns Tag wildcard patterns.
     * @return int Number of removed deferred registrations.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_TAG_PATTERN_IN_LIVE_INSTANCE, 10, 2)]
    public function unregisterDeferredByTagPatternInLiveInstance(object $instance, array $patterns): int
    {
        return $this->instanceRegistryDeferredHookManager->unregisterInstanceTagPatternDeferredEntries(
            $instance,
            $patterns,
        );
    }

    /**
     * Remove every active registration owned by one live instance that
     * targets the given WordPress hook name.
     *
     * @api
     * @param object $instance Live instance whose active registrations should be removed.
     * @param string $hook WordPress hook name.
     * @return int Number of removed active registrations.
     *
     * ! Only touches the active pool — deferred entries are never swept and
     * ! still activate when their trigger fires or when
     * ! {@see self::activateDeferredByHookInLiveInstance()} is called. Use
     * ! {@see self::unregisterDeferredByHookInLiveInstance()} for the deferred pool.
     */
    #[Filter(self::UNREGISTER_BY_HOOK_IN_LIVE_INSTANCE, 10, 2)]
    public function unregisterByHookInLiveInstance(object $instance, string $hook): int
    {
        return $this->removeActiveRecords(
            $instance,
            static fn(RuntimeRegistryHandlerEntry $record): bool => $record->hook === $hook,
        );
    }

    /**
     * Remove every active registration owned by one live instance whose hook
     * name matches the given wildcard pattern.
     *
     * @api
     * @param object $instance Live instance whose active registrations should be removed.
     * @param string $pattern Wildcard hook-name pattern.
     * @return int Number of removed active registrations.
     *
     * ! Only touches the active pool — deferred entries are never swept.
     */
    #[Filter(self::UNREGISTER_BY_HOOK_PATTERN_IN_LIVE_INSTANCE, 10, 2)]
    public function unregisterByHookPatternInLiveInstance(object $instance, string $pattern): int
    {
        HookPattern::assertValid($pattern);

        return $this->removeActiveRecords(
            $instance,
            static fn(RuntimeRegistryHandlerEntry $record): bool => HookPattern::matches($record->hook, $pattern),
        );
    }

    /**
     * Remove every active registration owned by one live instance carrying at
     * least one of the supplied tags.
     *
     * @api
     * @param object $instance Live instance whose active registrations should be removed.
     * @param array<int, string|\BackedEnum> $tags Tag list.
     * @return int Number of removed active registrations.
     */
    #[Filter(self::UNREGISTER_BY_TAGS_IN_LIVE_INSTANCE, 10, 2)]
    public function unregisterByTagsInLiveInstance(object $instance, array $tags): int
    {
        $tags = HookTagUtilities::normalizeTags($tags);
        if ($tags === []) return 0;

        return $this->removeActiveRecords(
            $instance,
            static fn(RuntimeRegistryHandlerEntry $record): bool => \array_intersect($tags, $record->tags) !== [],
        );
    }

    /**
     * Remove every active registration owned by one live instance carrying at
     * least one tag matching any supplied wildcard pattern.
     *
     * @api
     * @param object $instance Live instance whose active registrations should be removed.
     * @param array<int, string> $patterns Tag wildcard patterns.
     * @return int Number of removed active registrations.
     */
    #[Filter(self::UNREGISTER_BY_TAG_PATTERN_IN_LIVE_INSTANCE, 10, 2)]
    public function unregisterByTagPatternInLiveInstance(object $instance, array $patterns): int
    {
        if ($patterns === []) return 0;
        HookPattern::assertValidAll($patterns);

        return $this->removeActiveRecords(
            $instance,
            static fn(RuntimeRegistryHandlerEntry $record): bool => HookPattern::matchesAny($record->tags, $patterns),
        );
    }

    /**
     * Remove every active registration owned by one live instance, keeping
     * its deferred registrations untouched.
     *
     * Runtime "class scope" is the live owner itself: sibling instances of
     * the same class are never touched. Use
     * {@see self::unregisterDeferredByClassInLiveInstance()} for the deferred
     * pool.
     *
     * @api
     * @param object $instance Live instance whose active registrations should be removed.
     * @return int Number of removed active registrations.
     */
    #[Filter(self::UNREGISTER_BY_CLASS_IN_LIVE_INSTANCE)]
    public function unregisterByClassInLiveInstance(object $instance): int
    {
        return $this->removeActiveRecords(
            $instance,
            static fn(RuntimeRegistryHandlerEntry $record): bool => true,
        );
    }

    /**
     * Remove every active hook registration bound to one callable target of a
     * live instance (all priorities / attributes of that member).
     *
     * @api
     * @param array{0: object, 1: string}|\Closure|object $target `[$instance, 'member']`,
     *        a first-class callable/property-hook closure bound to the live instance,
     *        or an invokable object (targets its `__invoke`).
     * @return int Number of removed active registrations.
     *
     * ! Only touches the active pool — deferred entries are never swept and
     * ! still activate when their trigger fires or when
     * ! {@see self::activateDeferredByCallableInLiveInstance()} is called. Use
     * ! {@see self::unregisterDeferredByCallableInLiveInstance()} for the deferred pool.
     * @example
     * ```php
     * $registry->unregisterByCallableInLiveInstance($this->onInit(...)); // FCC, resolver will normalize into [object, string] where object is owner and string is its member
     * $registry->unregisterByCallableInLiveInstance($this); // class its __invoke() itself
     * $registry->unregisterByCallableInLiveInstance([$this, 'invocableObject']); // invocable object via property slot
     * $registry->unregisterByCallableInLiveInstance([$this->instance, 'method']); // Array callable method
     * $propertyHook {
     *  get => $this->propertyHook ??= fn() => true; // resolver will get `{closure:FQCN::$member::get():line}`; MUST BE AN INSTANCE CLOSURE FOR DETECTING OWNER
     * }
     * $registry->unregisterByCallableInLiveInstance($this->propertyHook); // bounded instance closure to owner returned by PHP8.4 property-hook, resolver will try to reflect closure to get [owner its $this] and [property name] from **closure declared site**.
     * ```
     */
    #[Filter(self::UNREGISTER_BY_CALLABLE_IN_LIVE_INSTANCE)]
    public function unregisterByCallableInLiveInstance(object|callable|array $target): int
    {
        [$instance, $targetName] = $this->runtimeResolver->resolveLiveCallableTarget($target);

        if ($instance === null || $targetName === null) {
            return 0;
        }

        return $this->removeActiveRecords(
            $instance,
            fn(RuntimeRegistryHandlerEntry $record): bool => $this->runtimeResolver->matchesCallableTarget(
                $record->hookKey,
                $targetName,
            ),
        );
    }

    /**
     * Remove every active registration matching the supplied predicate.
     *
     * @param callable(RuntimeRegistryHandlerEntry): bool $matches
     * @return int Number of removed active registrations.
     */
    private function removeActiveRecords(object $instance, callable $matches): int
    {
        $records = $this->weakRegistry[$instance] ?? [];
        if ($records === []) {
            return 0;
        }
        if (($this->registrationInProgress[$instance] ?? 0) > 0) {
            $this->logger->warning(__METHOD__, "Cannot unregister hooks on an instance that is currently on the process of being registered.", [
                'instance' => \get_debug_type($instance),
                'backtrace' => WPHooksBacktrace::capture(),
                'currentHookTimeline' => \current_filter()
            ]);
            return 0;
        }

        if (($this->unregistrationInProgress[$instance] ?? 0) > 0) {
            $this->logger->warning(__METHOD__, "Cannot unregister hooks on an instance that is currently on the process of being wiped.", [
                'instance' => \get_debug_type($instance),
                'backtrace' => WPHooksBacktrace::capture(),
                'currentHookTimeline' => \current_filter()
            ]);
            return 0;
        }

        $count = 0;

        foreach ($records as $idx => $record) {
            if ($record->releasedFromPool || !$matches($record)) {
                unset($records[$idx]);
                continue;
            }
            if (($this->unregistrationInProgress[$record] ?? 0) > 0) {
                $this->logger->warning(__METHOD__, "Cannot unregister entry that currently on the process of being unregistered.", [
                    'handlerLabel' => $record->invokerLabel,
                    'backtrace' => WPHooksBacktrace::capture(),
                    'currentHookTimeline' => \current_filter()
                ]);
                unset($records[$idx]);
                continue;
            }
            if (($this->registrationInProgress[$record] ?? 0) > 0) {
                $this->logger->warning(__METHOD__, "Cannot unregister entry that currently on the process of being registered.", [
                    'handlerLabel' => $record->invokerLabel,
                    'backtrace' => WPHooksBacktrace::capture(),
                    'currentHookTimeline' => \current_filter()
                ]);
                unset($records[$idx]);
                continue;
            }
            try {
                $this->unregistrationInProgress[$record] = ($this->unregistrationInProgress[$record] ?? 0) + 1;
                $record->releaseFromPool();
                $count++;
            } finally {
                $this->unregistrationInProgress[$record]--;
                $this->updateSnapshotGlobalHookCount();
            }
        }
        return $count;
    }

    /**
     * Remove every deferred registration bound to one callable target of a
     * live instance, without touching its active registrations.
     *
     * The counterpart of {@see self::activateDeferredByCallableInLiveInstance()}:
     * use it when the member must not activate later, e.g. after a runtime
     * disable, while still keeping any already-active priorities.
     *
     * @api
     * @param array{0: object, 1: string}|\Closure|object $target `[$instance, 'member']`,
     *        a first-class callable/property-hook closure bound to the live instance,
     *        or an invokable object (targets its `__invoke`).
     * @example
     * ```php
     * $registry->unregisterDeferredByCallableInLiveInstance($this->onInit(...)); // FCC, resolver will normalize into [object, string] where object is owner and string is its member
     * $registry->unregisterDeferredByCallableInLiveInstance($this); // class its __invoke() itself
     * $registry->unregisterDeferredByCallableInLiveInstance([$this, 'invocableObject']); // invocable object via property slot
     * $registry->unregisterDeferredByCallableInLiveInstance([$this->instance, 'method']); // Array callable method
     * $propertyHook {
     *  get => $this->propertyHook ??= fn() => true; // resolver will get `{closure:FQCN::$member::get():line}`; MUST BE AN INSTANCE CLOSURE FOR DETECTING OWNER
     * }
     * $registry->unregisterDeferredByCallableInLiveInstance($this->propertyHook); // bounded instance closure to owner returned by PHP8.4 property-hook, resolver will try to reflect closure to get [owner its $this] and [property name] from **closure declared site**.
     * ```
     * @return int Number of removed deferred registrations.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_CALLABLE_IN_LIVE_INSTANCE)]
    public function unregisterDeferredByCallableInLiveInstance(object|callable|array $target): int
    {
        [$instance, $targetName] = $this->runtimeResolver->resolveLiveCallableTarget($target);

        if ($instance === null || $targetName === null) {
            return 0;
        }

        return $this->instanceRegistryDeferredHookManager->unregisterInstanceCallableDeferredEntries(
            $instance,
            $targetName,
        );
    }

    /**
     * Optionally register the runtime control-plane event bridge with raw WordPress actions.
     * in case if wanted to use this registry via wordpress.
     * * Normally already registered by @see WPHooksContainerRegistry
     * * Init this if @see WPHooksContainerRegistry absent or this registry used independently
     *
     * Idempotent; {@see removeEventBridge()} clears the flag so the bridge can
     * be re-registered.
     *
     * @internal For internal test only, for production register via ContainerRegistry scanner itself
     * @private
     */
    public function initEventBridge(): void
    {
        if ($this->bridgeInitialized) {
            return;
        }
        $this->bridgeInitialized = true;
        $this->registerHooksOn($this);
    }

    /**
     * Remove the runtime control-plane event bridge listeners.
     *
     * Flips `$bridgeInitialized` back to false so {@see initEventBridge()} can
     * boot the bridge again — the pair is a reversible toggle.
     *
     * @internal For internal test purpose
     * @private
     */
    public function removeEventBridge(): void
    {
        if (!$this->bridgeInitialized) {
            return;
        }
        $this->bridgeInitialized = false;

        $this->unregisterHooksOn($this);
    }

    /**
     * Re-hydrate cached metadata entries into live handlers bound to
     * $instance, applying the registerIf gate per entry. Entries carrying
     * `deferRegisterUntilHook` are re-hydrated into the deferred pool
     * (trigger listener included) instead of being registered eagerly.
     *
     * @param list<InstanceHookMetadata> $entries Cached metadata entries.
     * @param object|ModuleHookMetadata $instance Owner instance to bind handlers to.
     *
     * @return list<RuntimeRegistryHandlerEntry>
     */
    private function registerCachedEntries(array $entries, object $instance): array
    {
        /** @var list<RuntimeRegistryHandlerEntry> $records */
        $records = [];
        /**
         * Attribute closures are templates shared by cached metadata. Fork them
         * per live registration so sibling instances (and repeated cache hits)
         * never share closure-local static state.
         * @var \WeakMap<\Closure, array<int, \Closure>>|null $forks
         */
        $forks = new \WeakMap();
        foreach ($entries as $attributeIndex => $entry) {
            $this->processMetadataEntry($entry, $instance, $attributeIndex, $records, $forks);
        }

        return $records;
    }

    /**
     * Process an individual hook metadata entry: checks the registration gate, 
     * creates the handler and entry via createHandlerAndEntry, and registers 
     * or defers the hook.
     */
    private function processMetadataEntry(
        InstanceHookMetadata $entryMeta,
        object $instance,
        int $attributeIndex,
        array &$records,
        ?\WeakMap $forks = null
    ): void {
        global $wp_filter;
        $isDeferred = $entryMeta->deferRegister || $entryMeta->deferRegisterUntilHook !== null;

        /**
         * Attribute closures are templates shared by cached metadata. Fork them
         * per live registration so sibling instances (and repeated cache hits)
         * never share closure-local static state.
         * @var \WeakMap<\Closure, array<int, \Closure>>|null $forks
         */
        $forks ??= new \WeakMap();

        if (!$isDeferred) {
            $gatePassed = $this->provider->evaluateRegistrationGate(
                $entryMeta->registerIf instanceof \Closure ? $this->forkClosure($entryMeta->registerIf, $entryMeta, $forks) : $entryMeta->registerIf,
                $entryMeta->registerIfParams ?? $this->provider->buildCallablePlan($entryMeta->registerIf instanceof \Closure ? $entryMeta->registerIf : null),
                $entryMeta->targetName,
                $instance
            );
            if (!$gatePassed) {
                $ownerLabel = $instance instanceof ModuleHookMetadata
                    ? $instance->outerClassString . '->' . $instance->identifier
                    : $instance::class;
                SharedUtils::isDevelopment() && $this->logger->info(
                    __METHOD__,
                    'registerIf for ' . $ownerLabel . '->' . $entryMeta->targetName . ' with hook ' . self::describeHook($entryMeta->hook) . ' and priority ' . (string) $entryMeta->priority . ' skipped'
                );
                return;
            }
        }

        try {
            [$handler, $record] = $this->createHandlerAndEntry($entryMeta, $instance, $attributeIndex, $isDeferred, $forks);
        } catch (\Throwable $e) {
            $this->logger->error(
                __METHOD__,
                'Skipping hook ' . $entryMeta->targetName . ' on ' . self::describeHook($entryMeta->hook) . ' — ' . $e->getMessage(),
            );

            return;
        }

        if ($isDeferred) {
            $deferUntil = $entryMeta->deferRegisterUntilHook;
            if ($deferUntil instanceof \Closure) {
                $deferUntil = $this->forkClosure($deferUntil, $entryMeta, $forks);
            }

            $this->instanceRegistryDeferredHookManager->deferManualRegistration(
                entry: $record,
                deferRegisterUntilHook: $deferUntil,
                entryMeta: $entryMeta,
                activateEntry: $this->activateRuntimeEntry
            );
        } else {
            try {
                $this->registrationInProgress[$record] = ($this->registrationInProgress[$record] ?? 0) + 1;
                $record->setOnEntryRemovalCallback($this->entryRemovalCommand);
                $records[] = $record->register();
                if ($record->hasCallbackRegisteredOnWordpress()) $this->wpHookDestructCommand[$wp_filter[$record->hook]] ??= $this->createWPHookDestructCommand($record->hook);
                $this->entriesByInvokers[$handler] = $record->self;
            } finally {
                $this->registrationInProgress[$record]--;
            }
        }
        $this->updateSnapshotGlobalHookCount();
    }

    /**
     * Build a per-registration closure forker. The returned callable memoizes
     * one fork per metadata slot, so all evaluation points of the same
     * registration (registration gate, deferred gate, executeIf, cleanup)
     * share that registration's static state.
     * !Static variables declared inside closure, will be cloned per fork, and become unique/isolated per registration.
     *
     * @param \WeakMap<\Closure, array<int, \Closure>> $forks
     * @return \Closure
     */
    private function forkClosure(\Closure $template, InstanceHookMetadata $registration, \WeakMap $forks): \Closure
    {
        if (!isset($forks[$template])) $forks[$template] = [];
        return $forks[$template][spl_object_id($registration)] ??= clone $template;
    }

    /**
     * Human-readable hook name for logs. Dynamic hooks are still closures at
     * this point, so they cannot be interpolated directly.
     */
    private static function describeHook(string|\Closure $hook): string
    {
        return $hook instanceof \Closure ? '(closure)' : $hook;
    }

    /**
     * Resolve the effective tag list for one metadata entry.
     *
     * Static tags and a tag closure are normalized/resolved per registration,
     * so cached metadata stays safe for instance-specific tags.
     * @param \WeakMap<\Closure, array<int, \Closure>> $forks
     * @return array<int, string>
     */
    private function resolveInstanceTags(InstanceHookMetadata $metadata, object $instance, \WeakMap $forks): array
    {
        if ($metadata->tagCallable === null) return HookTagUtilities::normalizeTags($metadata->tags ?? []);

        $tagCallable = $this->forkClosure($metadata->tagCallable, $metadata, $forks);

        return HookTagUtilities::normalizeTags(
            $this->provider->resolveTagCallable(
                $tagCallable,
                $metadata->tagCallableParams ?? [],
                $metadata->targetName,
                $instance,
            ),
        );
    }

    /**
     * Resolve a dynamic hook name against the live owner at registration time.
     *
     * Cached metadata keeps the raw closure and its callable plan, so sibling
     * instances never inherit the first instance's resolved hook name.
     * @param \WeakMap<\Closure, array<int, \Closure>> $forks
     */
    private function resolveInstanceHookName(InstanceHookMetadata $metadata, object $instance, \WeakMap $forks): string
    {
        if (!$metadata->hook instanceof \Closure) return $metadata->hook;

        $hook = $this->forkClosure($metadata->hook, $metadata, $forks);

        $ownerLabel = $instance instanceof ModuleHookMetadata
            ? $instance->outerClassString . '->' . $instance->identifier
            : $instance::class;

        return $this->provider->resolveHookName(
            $hook,
            $metadata->hookParams ?? [],
            $ownerLabel . '->' . $metadata->targetName,
            $instance,
        );
    }

    /**
     * @param bool $isDeferred
     * @param \WeakMap<\Closure, array<int, \Closure>> $forks
     * @return array{
     *  HookInvoker, 
     *  ($isDeferred is true ? DeferredHookEntryHandler : RuntimeRegistryHandlerEntry)
     * }
     */
    private function createHandlerAndEntry(
        InstanceHookMetadata $metadata,
        object $instance,
        int $attributeIndex,
        bool $isDeferred,
        \WeakMap $forks
    ): array {
        $weakRef = WeakReference::create($instance);
        $hookName = $this->resolveInstanceHookName($metadata, $instance, $forks);
        $resolvedTags = $this->resolveInstanceTags($metadata, $instance, $forks);

        $registerIf = $metadata->registerIf instanceof \Closure ? $this->forkClosure($metadata->registerIf, $metadata, $forks) : null;
        $executeIf = $metadata->executeIf instanceof \Closure ? $this->forkClosure($metadata->executeIf, $metadata, $forks) : null;
        $onUnregisterDo = $metadata->onUnregisterDo instanceof \Closure ? $this->forkClosure($metadata->onUnregisterDo, $metadata, $forks) : null;
        $debugDeferredRegistration = $metadata->debugDeferredRegistration instanceof \Closure ? $this->forkClosure($metadata->debugDeferredRegistration, $metadata, $forks) : null;
        $debugLiveRegistration = $metadata->debugLiveRegistration instanceof \Closure ? $this->forkClosure($metadata->debugLiveRegistration, $metadata, $forks) : null;
        $debugLiveUnregistration = $metadata->debugLiveUnregistration instanceof \Closure ? $this->forkClosure($metadata->debugLiveUnregistration, $metadata, $forks) : null;

        $hookKey = new HookKey(
            class: (string) \spl_object_id($instance),
            method: $metadata->targetName,
            target: $metadata->target,
            priority: $metadata->priority,
            type: $metadata->type,
            acceptedArgs: $metadata->acceptedArgs,
            attributeIndex: $attributeIndex,
        );
        $handler = match ($metadata->target) {
            'method' => HookInvoker::runtimeMethod(
                instanceRef: $weakRef,
                hookName: $hookName,
                priority: $metadata->priority,
                method: $metadata->targetName,
                visibility: $metadata->visibility,
                type: $metadata->type,
                acceptedArgs: $metadata->acceptedArgs,
                executeIf: $executeIf,
                hookPlanProvider: $this->provider,
                executeIfParams: $metadata->executeIfParams,
                hookArgNames: $metadata->hookArgNames,
                once: $metadata->once,
                onUnregisterDo: $onUnregisterDo,
                onUnregisterDoParams: $metadata->onUnregisterDoParams,
                debugDeferredRegistration: $debugDeferredRegistration,
                debugDeferredRegistrationParams: $metadata->debugDeferredRegistrationParams,
                debugLiveRegistration: $debugLiveRegistration,
                debugLiveRegistrationParams: $metadata->debugLiveRegistrationParams,
                debugLiveUnregistration: $debugLiveUnregistration,
                debugLiveUnregistrationParams: $metadata->debugLiveUnregistrationParams,
                logger: $this->logger,
            ),
            'property', 'property-hook' => HookInvoker::runtimeProperty(
                instanceRef: $weakRef,
                hookName: $hookName,
                priority: $metadata->priority,
                property: $metadata->targetName,
                visibility: $metadata->visibility,
                type: $metadata->type,
                acceptedArgs: $metadata->acceptedArgs,
                executeIf: $executeIf,
                hookPlanProvider: $this->provider,
                executeIfParams: $metadata->executeIfParams,
                hookArgNames: $metadata->hookArgNames,
                once: $metadata->once,
                onUnregisterDo: $onUnregisterDo,
                onUnregisterDoParams: $metadata->onUnregisterDoParams,
                debugDeferredRegistration: $debugDeferredRegistration,
                debugDeferredRegistrationParams: $metadata->debugDeferredRegistrationParams,
                debugLiveRegistration: $debugLiveRegistration,
                debugLiveRegistrationParams: $metadata->debugLiveRegistrationParams,
                debugLiveUnregistration: $debugLiveUnregistration,
                debugLiveUnregistrationParams: $metadata->debugLiveUnregistrationParams,
                logger: $this->logger,
            ),
        };
        $entry = match ($isDeferred) {
            true => new DeferredHookEntryHandler(
                hook: $hookName,
                handler: $handler,
                type: $metadata->type,
                priority: $metadata->priority,
                acceptedArgs: $metadata->acceptedArgs,
                tags: $resolvedTags,
                registerIf: $registerIf,
                registerIfParams: $metadata->registerIfParams,
                executeIf: $executeIf,
                executeIfParams: $metadata->executeIfParams,
                once: $metadata->once,
                onUnregisterDo: $onUnregisterDo,
                onUnregisterDoParams: $metadata->onUnregisterDoParams,
                key: $hookKey,
                instance: $weakRef,
                logger: $this->logger,
            ),
            default => new RuntimeRegistryHandlerEntry(
                hook: $hookName,
                handler: $handler,
                type: $metadata->type,
                priority: $metadata->priority,
                acceptedArgs: $metadata->acceptedArgs,
                tags: $resolvedTags,
                registerIf: $registerIf,
                registerIfParams: $metadata->registerIfParams,
                once: $metadata->once,
                executeIf: $executeIf,
                executeIfParams: $metadata->executeIfParams,
                onUnregisterDo: $onUnregisterDo,
                onUnregisterDoParams: $metadata->onUnregisterDoParams,
                hookKey: $hookKey,
                owner: $weakRef,
                logger: $this->logger,
            ),
        };
        $handler->setCleanupCallback($this->removeRuntimeHook);
        return [$handler, $entry];
    }

    /**
     * Activate a deferred runtime entry: register the handler with WordPress
     * and record it under the owner instance.
     * @var ActivateRuntimeEntry
     * @return bool True when the entry was activated.
     */
    private ?\Closure $activateRuntimeEntry = null {
        get {
            if ($this->activateRuntimeEntry !== null) return $this->activateRuntimeEntry;
            $self = $this->self;
            return $this->activateRuntimeEntry = static function (DeferredHookEntryHandler $deferredEntry) use ($self): bool {
                global $wp_filter;
                $registry = $self->get() ?? null;
                if ($registry === null) return false;

                /** @var \WeakMap<DeferredHookEntryHandler, object{
                 *  lock: bool,
                 *  transferred: bool,
                 *  activeEntry: ?WeakReference<RuntimeRegistryHandlerEntry>,
                 * }> */
                static $deferredActivationGuard = new \WeakMap();
                $deferredActivationGuard[$deferredEntry] ??= new class($self, $deferredEntry->handler->label, __METHOD__) {
                    public bool $lock = false;
                    public bool $transferred = false;
                    /** @var ?WeakReference<RuntimeRegistryHandlerEntry> */
                    public ?WeakReference $activeEntry = null;
                    /**
                     * @param WeakReference<WPHooksInstanceRegistry> $registryRef
                     */
                    public function __construct(
                        private WeakReference $registryRef,
                        public readonly string $handlerLabel,
                        public readonly string $logLocation
                    ) {}

                    public function __destruct()
                    {
                        if (WPHooksInstanceRegistry::$shutdownPhase) return;
                        $entry = $this->activeEntry?->get() ?? null;
                        $registry = $this->registryRef->get() ?? null;
                        if ($registry === null) return;
                        $logLocation = $this->logLocation . '::' . __FUNCTION__ . '()';

                        \Closure::bind(static function (WPHooksInstanceRegistry $registry, ?RuntimeRegistryHandlerEntry $entry, string $handlerLabel, string $logLocation) {
                            $result = $entry?->hasCallbackRegisteredOnWordpress() ?? false;
                            if (!$result) $entry?->releaseFromPool();

                            SharedUtils::isDevelopment() && $registry->logger->debug($logLocation, 'Deferred hook activation result:', [
                                'activatedHandler' => $handlerLabel,
                                'entryIsStillActiveOnLiveRegistrationPool' => ($entry?->hasCallbackRegisteredOnWordpress() ?? false) ? true : false,
                                'entryObjectID' => $entry === null ? 'GC (Garbage Collected)' : 'Still alive: #' . \spl_object_id($entry),
                                'trace' => !$result ? WPHooksBacktrace::capture() : "No trace for successful activation."
                            ]);
                            $registry->reconcileBookkeeping(false);
                        }, null, $registry)($registry, $entry, $this->handlerLabel, $logLocation);
                    }
                };

                if ($deferredActivationGuard[$deferredEntry]->transferred || $deferredActivationGuard[$deferredEntry]->lock) return false;

                $owner = $deferredEntry->instance?->get();
                if ($owner === null) return false;
                $record = RuntimeRegistryHandlerEntry::fromDeferredEntryDTO($deferredEntry);
                $deferredActivationGuard[$deferredEntry]->activeEntry = $record->self;

                try {
                    $deferredActivationGuard[$deferredEntry]->lock = true;
                    $registry->registrationInProgress[$record] = ($registry->registrationInProgress[$record] ?? 0) + 1;
                    $records = $registry->weakRegistry[$owner] ?? [];
                    $record->setOnEntryRemovalCallback($registry->entryRemovalCommand);
                    $records[] = $record;
                    $registry->entriesByInvokers[$record->handler] = $record->self;
                    $registry->weakRegistry[$owner] = $records;
                    $record->register();
                    if ($record->hasCallbackRegisteredOnWordpress()) $registry->wpHookDestructCommand[$wp_filter[$record->hook]] ??= $registry->createWPHookDestructCommand($record->hook);
                    /**
                     * Mark true regardless outcome, wordpress hook registration return type always `true`
                     * Registry forbid removal during activation, but Wordpress hook registry is still authoritative one, any mutation there must be respected.
                     */
                    return $deferredActivationGuard[$deferredEntry]->transferred = true;
                } finally {
                    --$registry->registrationInProgress[$record];
                    if (($registry->registrationInProgress[$record] ?? 0) === 0) $deferredActivationGuard[$deferredEntry]->lock = false;
                }
            };
        }
    }

    /**
     * Detach a runtime handler from WordPress (once-consume or
     * instance-lifetime cleanup). The owner is passed as a WeakReference so
     * the callback never keeps the instance alive — only the record drop
     * touches it, and only when it still exists.
     * @internal
     * @var (\Closure(HookInvoker, bool = false): void) $removeRuntimeHook
     */
    private ?\Closure $removeRuntimeHook = null {
        get {
            if ($this->removeRuntimeHook !== null) return $this->removeRuntimeHook;
            $self = $this->self;
            return $this->removeRuntimeHook = static function (
                HookInvoker $invoker,
                bool $invokerDied = false,
            ) use ($self): void {
                $registry = $self->get() ?? null;
                if ($registry === null) return;
                $entry = null;

                /** @var \WeakMap<HookInvoker, int> */
                static $dispatchDepth = new \WeakMap();
                if (($dispatchDepth[$invoker] ?? 0) >= 1) return; // prevent same invoker double re-entrancy

                try {
                    $dispatchDepth[$invoker] = ($dispatchDepth[$invoker] ?? 0) + 1;
                    $entry = ($registry->entriesByInvokers[$invoker] ?? null)?->get() ?? null;
                    if ($entry === null || $entry->releasedFromPool) return;
                    $entry->releaseFromPool();
                    if (!$invokerDied) return;
                    if (SharedUtils::isDevelopment()) {
                        if ($registry->clearingAllBookkeeping) return;
                        $registry->logger->debug(__METHOD__, "Unregistration via invoker destruction: {$entry->invokerLabel}", [
                            'removalTrace' => WPHooksBacktrace::capture(),
                            'currentHookTimeline' => \current_filter()
                        ]);
                    }
                } finally {
                    $dispatchDepth[$invoker]--;
                }
            };
        }
    }

    /** @var callable(RuntimeRegistryHandlerEntry $entry): void */
    private ?\Closure $entryRemovalCommand = null {
        get {
            if ($this->entryRemovalCommand !== null) return $this->entryRemovalCommand;
            $self = $this->self;
            $queuedHooksCleaner = $this->queuedHooksCleaner;
            return $this->entryRemovalCommand = static function (RuntimeRegistryHandlerEntry $entry) use ($queuedHooksCleaner, $self): void {
                $queuedHooksCleaner->scheduleCleanUpCallback($entry);
                $registry = $self->get();
                if ($registry === null) return;

                /**
                 * @var \WeakMap<RuntimeRegistryHandlerEntry, object>
                 */
                static $finalizer = new \WeakMap();
                $finalizer[$entry] ??= new class($self) {
                    /**
                     * @param \WeakReference<WPHooksInstanceRegistry> $registryRef
                     */
                    public function __construct(private \WeakReference $registryRef) {}
                    public function __destruct()
                    {
                        $registry = $this->registryRef->get();
                        if ($registry === null) return;
                        $registry->reconcileBookkeeping(false);
                    }
                };

                try {
                    $registry->unregistrationInProgress[$entry] = ($registry->unregistrationInProgress[$entry] ?? 0) + 1;
                    SharedUtils::isDevelopment() && $registry->logger->debug(__METHOD__, "Removing runtime entry: {$entry->invokerLabel}");
                    $registry->cleanUpInstance($entry);
                } finally {
                    $registry->unregistrationInProgress[$entry]--;
                }
            };
        }
    }
    protected function cleanUpInstance(RuntimeRegistryHandlerEntry $entry): void
    {
        $owner = $entry->owner?->get();
        if ($owner === null || !isset($this->weakRegistry[$owner])) return;
        $handler = $entry->handler;
        $snapshotRecords = $this->weakRegistry[$owner];
        try {
            $this->weakRegistry[$owner] = array_filter(
                $snapshotRecords,
                static fn(RuntimeRegistryHandlerEntry $record): bool => $record !== $entry,
            );
            unset($entry);
            if ($handler === null) return;
            if (isset($this->entriesByInvokers[$handler])) unset($this->entriesByInvokers[$handler]);
        } finally {
            unset($snapshotRecords);
            $this->updateSnapshotGlobalHookCount();
        }
    }
    /**
     * @param non-empty-string $hookName WP_Hook hook name
     */
    protected function createWPHookDestructCommand(string $hookName)
    {
        return new class($this->self, $hookName, __METHOD__ . '()') {
            /**
             * @param WeakReference<WPHooksInstanceRegistry> $registryWeakRef
             */
            public function __construct(
                private private(set) WeakReference $registryWeakRef,
                public readonly string $hookName,
                private readonly string $logLocation
            ) {}
            public function __destruct()
            {
                global $wp_filter;
                $registry = $this->registryWeakRef->get();
                if ($registry === null || WPHooksInstanceRegistry::$shutdownPhase) return;
                $logLocation = $this->logLocation . '::' . __FUNCTION__ . '()';
                // replaced?
                if (($wp_filter[$this->hookName] ?? null) instanceof \WP_Hook) {
                    /**
                     * @param self $sentinel `self` in closure refers to bounded class, not this anon class.
                     * But LSP lexical scope still treat as this anon class though, so full autocomplete still working.
                     */
                    $cb = $this->closureBindRegistry(static function (WPHooksInstanceRegistry $registry, string $hookName, object $sentinel) use ($logLocation) {
                        global $wp_filter;
                        $registry->reconcileBookkeeping(false);
                        $wpHook = $wp_filter[$hookName] ?? null;
                        if ($wpHook === null) return;
                        SharedUtils::isDevelopment() && $registry->logger->debug($logLocation, "WP_Hook object GC\'ed: Affected hook name: {$hookName}, but WP_Hook being re-added/replaced. Rehooking sentinel.");
                        $registry->wpHookDestructCommand[$wpHook] ??= clone $sentinel;
                    });
                    $cb($registry, $this->hookName, $this);
                    return;
                }

                $cb = $this->closureBindRegistry(static function (WPHooksInstanceRegistry $registry, string $hookName) use ($logLocation) {
                    if ($registry->weakRegistry->count() === 0) return;
                    $registry->reconcileBookkeeping(false);
                    SharedUtils::isDevelopment() && $registry->logger->debug($logLocation, "WP_Hook object GC\'ed: Affected hook name: {$hookName}", [
                        'backtrace' => WPHooksBacktrace::capture(),
                        'currentHookTimeline' => \current_filter()
                    ]);
                });
                $cb($registry, $this->hookName);
                $registry->updateSnapshotGlobalHookCount();
            }

            /**
             * @template T
             * @param T $callback
             * @param-closure-this WPHooksInstanceRegistry $callback 
             * @return T
             */
            private function closureBindRegistry(\Closure $callback): ?\Closure
            {
                $registry = $this->registryWeakRef->get();
                if (!$registry) return null;
                return \Closure::bind($callback, null, $registry);
            }
        };
    }
}
