<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Registry;

use Spatie\Backtrace\Backtrace;
use Spatie\Backtrace\Frame;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use WPLokerBJM\Core\Container\Support\WPHooks\Indexers\EntriesIndexer;
use WPLokerBJM\Core\Container\Support\WPHooks\Debug\WPHooksBacktrace;
use WPLokerBJM\Core\Container\Support\WPHooks\Invoker\HookInvoker;
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\{HookLoggerInterface, NullHookLogger};
use Psr\Container\ContainerInterface;
use WPLokerBJM\Core\Container\Support\WPHooks\{Registrations\HookRegistration, Registrations\HookKey, Provider\WPHookPlanProvider, WPHooksScanner};
use WPLokerBJM\Core\Container\Support\WPHooks\Utilities\{HookPattern, HookTagUtilities};
use WPLokerBJM\Core\Container\Support\WPHooks\Abstract\{ModuleHookMetadata};
use WPLokerBJM\Core\Container\Attributes\{Action, Filter};
use WPLokerBJM\Core\Container\Support\WPHooks\Janitor\QueuedHooksCleaner;
use WPLokerBJM\Core\Container\Support\WPHooks\Trait\{DeferredHooksTrait};
use WPLokerBJM\Shared\Utilities\SharedUtils;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Handlers\ContainerRegistryHandlerEntry;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\{
    ContainerRegistryDeferredHookManager
};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Handlers\DeferredHookEntryHandler;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Resolver\ContainerRegistryHookTargetResolver;
use WeakReference;

/**
 * Registry for singleton services from DI container, replacing global class static method approach.
 * Service resolution is deferred to hook-fire time (lazy loading).
 * @phpstan-import-type HookType from HookRegistration
 * @phpstan-import-type CallablePlan from WPHookPlanProvider
 * @phpstan-import-type HandlerEntry from ContainerRegistryHandlerEntry
 * @phpstan-import-type HookTargetResolve from ContainerRegistryDeferredHookManager
 * @phpstan-type ActivateEntry \Closure(DeferredHookEntryHandler): bool
 */
class WPHooksContainerRegistry
{

    #region deferred handlers activation hooks
    public const ACTIVATE_DEFERRED_BY_HOOK = 'wphooks_container_activate_deferred_by_hook';
    public const ACTIVATE_DEFERRED_BY_CLASS = 'wphooks_container_activate_deferred_by_class';
    public const ACTIVATE_DEFERRED_BY_CALLABLE = 'wphooks_container_activate_deferred_by_callable';
    public const ACTIVATE_DEFERRED_BY_TAGS = 'wphooks_container_activate_deferred_by_tags';
    public const ACTIVATE_DEFERRED_BY_NAMESPACE = 'wphooks_container_activate_deferred_by_namespace';
    public const ACTIVATE_DEFERRED_BY_HOOK_PATTERN = 'wphooks_container_activate_deferred_by_hook_pattern';
    public const ACTIVATE_DEFERRED_BY_TAG_PATTERN = 'wphooks_container_activate_deferred_by_tag_pattern';
    #endregion

    #region deferred handlers unregistration hooks
    public const UNREGISTER_DEFERRED_BY_CALLABLE = 'wphooks_container_unregister_deferred_by_callable';
    public const UNREGISTER_DEFERRED_BY_HOOK = 'wphooks_container_unregister_deferred_by_hook';
    public const UNREGISTER_DEFERRED_BY_CLASS = 'wphooks_container_unregister_deferred_by_class';
    public const UNREGISTER_DEFERRED_BY_NAMESPACE = 'wphooks_container_unregister_deferred_by_namespace';
    public const UNREGISTER_DEFERRED_BY_TAGS = 'wphooks_container_unregister_deferred_by_tags';
    public const UNREGISTER_DEFERRED_BY_HOOK_PATTERN = 'wphooks_container_unregister_deferred_by_hook_pattern';
    public const UNREGISTER_DEFERRED_BY_TAG_PATTERN = 'wphooks_container_unregister_deferred_by_tag_pattern';
    #endregion

    #region active handlers unregistration hooks
    public const UNREGISTER_BY_CALLABLE = 'wphooks_container_unregister_by_callable';
    public const UNREGISTER_BY_HOOK = 'wphooks_container_unregister_by_hook';
    public const UNREGISTER_BY_CLASS = 'wphooks_container_unregister_by_class';
    public const UNREGISTER_BY_NAMESPACE = 'wphooks_container_unregister_by_namespace';
    public const UNREGISTER_BY_TAGS = 'wphooks_container_unregister_by_tags';
    public const UNREGISTER_BY_HOOK_PATTERN = 'wphooks_container_unregister_by_hook_pattern';
    public const UNREGISTER_BY_TAG_PATTERN = 'wphooks_container_unregister_by_tag_pattern';
    #endregion

    /**
     * Control-plane bridge: selector event name → registry method.
     *
     * @var array<string, non-empty-string>
     */
    public const EVENT_BRIDGE_HOOKS = [
        self::ACTIVATE_DEFERRED_BY_HOOK => 'activateDeferredByHook',
        self::ACTIVATE_DEFERRED_BY_CLASS => 'activateDeferredByClass',
        self::ACTIVATE_DEFERRED_BY_CALLABLE => 'activateDeferredByCallable',
        self::ACTIVATE_DEFERRED_BY_TAGS => 'activateDeferredByTags',
        self::ACTIVATE_DEFERRED_BY_NAMESPACE => 'activateDeferredByNamespace',
        self::ACTIVATE_DEFERRED_BY_HOOK_PATTERN => 'activateDeferredByHookPattern',
        self::ACTIVATE_DEFERRED_BY_TAG_PATTERN => 'activateDeferredByTagPattern',
        self::UNREGISTER_DEFERRED_BY_CALLABLE => 'unregisterDeferredByCallable',
        self::UNREGISTER_DEFERRED_BY_HOOK => 'unregisterDeferredByHook',
        self::UNREGISTER_DEFERRED_BY_CLASS => 'unregisterDeferredByClass',
        self::UNREGISTER_DEFERRED_BY_NAMESPACE => 'unregisterDeferredByNamespace',
        self::UNREGISTER_DEFERRED_BY_TAGS => 'unregisterDeferredByTags',
        self::UNREGISTER_DEFERRED_BY_HOOK_PATTERN => 'unregisterDeferredByHookPattern',
        self::UNREGISTER_DEFERRED_BY_TAG_PATTERN => 'unregisterDeferredByTagPattern',
        self::UNREGISTER_BY_CALLABLE => 'unregisterByCallable',
        self::UNREGISTER_BY_HOOK => 'unregisterByHook',
        self::UNREGISTER_BY_CLASS => 'unregisterByClass',
        self::UNREGISTER_BY_NAMESPACE => 'unregisterByNamespace',
        self::UNREGISTER_BY_TAGS => 'unregisterByTags',
        self::UNREGISTER_BY_HOOK_PATTERN => 'unregisterByHookPattern',
        self::UNREGISTER_BY_TAG_PATTERN => 'unregisterByTagPattern',
    ];

    /**
     * @var array<string, ContainerRegistryHandlerEntry>
     */
    protected array $handlers = [];

    /**
     * @var \WeakMap<HookInvoker, WeakReference<ContainerRegistryHandlerEntry>>
     */
    protected \WeakMap $entriesByInvokers;

    public protected(set) bool $initialized = false;
    public protected(set) bool $bridgeInitialized = false;
    /** @var WeakReference<static> */
    public protected(set) WeakReference $self { get => $this->self ??= WeakReference::create($this); }
    public protected(set) bool $clearingAllBookkeeping = false;
    // prevent re-entrancy possibly triggered from side-effect like OnUnregisterDo or other event like __destruct from re-entering and scanning full-pool again
    public protected(set) int $reconciliationInProgress = 0;
    public protected(set) int $registrationsInProgress = 0;
    public protected(set) int $snapshotNamedHookCount = 0;
    /** @var \WeakMap<ContainerRegistryHandlerEntry, int> */
    protected \WeakMap $activationInProgress;
    /** @var \WeakMap<ContainerRegistryHandlerEntry, int> */
    protected \WeakMap $unregistrationInProgress;
    public static bool $shutdownPhase = false;
    public static bool $shutdownFunctionRegistered = false;
    /**
     * Indirectly trigger our own __destruct when WP_Hook object were GC'ed
     * Scenario where 3rd party retain our handler's invoker refcount but not the WP_Hook object itself
     * When the value of this weakmap GC'ed it will trigger registry cleanup from __destruct.
     * Normally plugin may just do remove_all_*() instead bother searching our invoker in global.
     * @var \WeakMap<\WP_Hook, object>
     */
    protected \WeakMap $wpHookDestructCommand;

    /**
     * @param ContainerInterface $container
     * @param WPHooksScanner $scanner Discovers hook registrations from the live container entries.
     * @param WPHookPlanProvider $planProvider Plan provider for condition/hook-name resolution.
     * @param ContainerRegistryDeferredHookManager $containerRegistryDeferredHookManager Deferred hook manager.
     * @param ContainerRegistryHookTargetResolver $resolverTarget Resolves callable targets to class/method pairs.
     * @param EntriesIndexer $entriesIndexer For fast lookup of handler indexes.
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private WPHooksScanner $scanner,
        private WPHookPlanProvider $planProvider,
        private ContainerRegistryDeferredHookManager $containerRegistryDeferredHookManager,
        private ContainerRegistryHookTargetResolver $resolverTarget = new ContainerRegistryHookTargetResolver(),
        private ?QueuedHooksCleaner $queuedHooksCleaner = null,
        private EntriesIndexer $entriesIndexer = new EntriesIndexer(),
        private readonly HookLoggerInterface $logger = new NullHookLogger(),
    ) {
        $this->entriesByInvokers = new \WeakMap();
        $this->queuedHooksCleaner ??= new QueuedHooksCleaner($logger);
        $this->wpHookDestructCommand = new \WeakMap();
        $this->activationInProgress = new \WeakMap();
        $this->unregistrationInProgress = new \WeakMap();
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

        if (!empty($this->handlers)) {
            foreach ($this->handlers as $entry) {
                $entry->releaseFromPool();
            }
        }
        $this->entriesByInvokers = new \WeakMap();
        $this->containerRegistryDeferredHookManager->releaseAllBookkeeping();
        $this->removeEventBridge();
        $this->handlers = [];
        $this->clearingAllBookkeeping = false;
        $this->initialized = false;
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
             * @param WeakReference<WPHooksContainerRegistry> $registryRef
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
        if ($this->clearingAllBookkeeping || $this->reconciliationInProgress > 0 || empty($this->handlers)) return $count;
        if ((!$fullPoolCheck && $this->snapshotNamedHookCount === \count($wp_filter))) {
            return $count;
        }

        try {
            $this->reconciliationInProgress++;
            foreach ($this->handlers as $entry) {
                if ($entry->hasCallbackRegisteredOnWordpress()) continue;
                if (
                    $entry->handler !== null &&
                    ($entry->handler->isDestructed || $entry->releasedFromPool)
                ) {
                    continue;
                }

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
            $deferredRegistrationScheduler = $this->containerRegistryDeferredHookManager->checkSchedulers();
            return $count;
        } finally {
            $this->reconciliationInProgress--;
        }
    }

    /**
     * Register the control-plane event bridge with raw WordPress actions.
     *
     * Idempotent; {@see removeEventBridge()} clears the flag so the bridge can
     * be re-registered. Array callables keep every listener removable.
     *
     * @internal For internal test only, for production register via scanner itself(container naturally should have this class as service)
     * !Registering via this method couples this class refCount to global $wp_filter
     * @private
     */
    public function initEventBridge(): void
    {
        if ($this->bridgeInitialized) {
            return;
        }
        $this->bridgeInitialized = true;

        foreach (self::EVENT_BRIDGE_HOOKS as $hook => $method) {
            (void) \add_action($hook, [$this, $method], 10, 1);
        }
        $this->updateSnapshotGlobalHookCount();
    }

    /**
     * Remove the control-plane event bridge listeners.
     *
     * Flips `$bridgeInitialized` back to false so {@see initEventBridge()} can
     * boot the bridge again — the pair is a reversible toggle, not a one-way
     * switch.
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

        foreach (self::EVENT_BRIDGE_HOOKS as $hook => $method) {
            (void) \remove_action($hook, [$this, $method], 10);
        }
        $this->updateSnapshotGlobalHookCount();
    }

    /**
     * Register all stored hooks with WordPress via add_action/add_filter.
     * @api
     */
    public function initialize(): void
    {
        if ($this->initialized || $this->registrationsInProgress > 0) return;
        try {
            $this->registrationsInProgress++;
            $this->registerAll($this->scanner->getHookRegistrations());
        } finally {
            $this->registrationsInProgress--;
            $this->initialized = true;
            $this->reconcileBookkeeping(false);
            $this->updateSnapshotGlobalHookCount();
        }
    }

    #region deferred handlers activation methods

    /**
     * Activate all deferred handlers registered for a specific WordPress hook.
     *
     * Moves matching HookInvoker instances from $this->deferredHandlers
     * into $this->handlers and registers them with WordPress via add_action/add_filter.
     * Handlers that have already been activated are silently skipped.
     *
     * **Example:**
     * ```php
     * $registry->activateDeferredByHook('init');
     * ```
     ** types autocomplete DX generated by generate-meta-hooks.php
     * @api
     * @param string $hook WordPress hook name.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_HOOK, 10, 1)]
    public function activateDeferredByHook(string $hook): int
    {
        return $this->containerRegistryDeferredHookManager->activateDeferredByHook(
            $hook,
            $this->activateEntry
        );
    }

    /**
     * Activate all deferred handlers belonging to a specific service class.
     *
     * Scans all deferred hooks and activates any ContainerLazyHookInvoker whose owning
     * class matches the given FQCN. Already-active handlers are silently skipped.
     *
     * **Example:**
     * ```php
     * $registry->activateDeferredByClass(WPGraphQL::class);
     * ```
     * @api
     * @param class-string|object $class Fully qualified class name.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_CLASS, 10, 1)]
    public function activateDeferredByClass(string|object $class): int
    {
        return $this->containerRegistryDeferredHookManager->activateDeferredByClass(
            \is_object($class) ? \get_class($class) : $class,
            $this->activateEntry
        );
    }

    /**
     * Activate deferred hook handlers matching the specified target callable or identifier.
     *
     * Scans the deferred handlers pool and transfers matching entries to the active pool,
     * registering them immediately with WordPress via `add_action()` or `add_filter()`.
     * Works seamlessly across standard instance methods, first-class callables, PHP 8.4
     * property hooks, array targets, and class-string identifiers.
     *
     * Already-activated handlers are silently skipped to prevent duplicate registrations.
     *
     * @example
     * ```php
     * $registry->activateDeferredByCallable($this->graphQL->setCacheHeader(...)); // FCC, resolver will normalize into [FQCN, member]
     * $registry->activateDeferredByCallable([$this, 'method']); // array callable
     * $registry->activateDeferredByCallable([$this, 'invocableObject']); // invocable object via property slot
     * $registry->activateDeferredByCallable(GraphQLService::class . '::setCacheHeader'); // string
     * $registry->activateDeferredByCallable($this); // instance its own __invoke
     * $propertyHook {
     *  get => $this->propertyHook ??= static fn() => true; // resolver will get `{closure:FQCN::$member::get():line}`
     * }
     * $registry->activateDeferredByCallable($this->propertyHook); // closure returned by PHP 8.4 property-hook getter lexical scope, resolver will try to reflect closure to get [closure scope class name] and [property name] from **closure declared site**, producing [FQCN, member].
     * ```
     * @note !object will be normalized as class-string
     *
     * @param HookTargetResolve $target First-class callable, array `[$object, 'method']`,
     *                                  string `'Class::method'`, or invokable property reference.
     * ! active all attribute attached to property or method
     * @api
     * @throws \InvalidArgumentException If the target cannot be resolved to a valid class and member.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_CALLABLE, 10, 1)]
    public function activateDeferredByCallable(callable|string|array $target): int
    {
        return $this->containerRegistryDeferredHookManager->activateDeferredByCallable(
            $target,
            $this->activateEntry
        );
    }

    /**
     * Activate all deferred handlers carrying at least one of the given tags.
     *
     * Scans the deferred handlers pool and transfers matching entries to the
     * active pool, registering them immediately with WordPress. A hook matches
     * when any of its tags intersects the query set. Already-active handlers
     * are silently skipped.
     *
     * **Example:**
     * ```php
     * $registry->activateDeferredByTags(['cache', 'seo']);
     * $registry->activateDeferredByTags([HookTag::Cache]);
     * ```
     * @api
     * @param array<int, string|\BackedEnum> $tags Tag list to activate.
     * @return int Number of handlers activated.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_TAGS, 10, 1)]
    public function activateDeferredByTags(array $tags): int
    {
        $tags = HookTagUtilities::normalizeTags($tags);

        return $this->containerRegistryDeferredHookManager->activateDeferredByTags(
            $tags,
            $this->activateEntry
        );
    }

    /**
     * Activate all deferred handlers belonging to a service namespace.
     *
     * A class matches when it equals the namespace or starts with it followed
     * by a backslash, so 'App\Core' never matches 'App\CoreExtra\Foo'.
     * @api
     * @param string $namespace Fully qualified namespace prefix.
     * @return int Number of handlers activated.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_NAMESPACE, 10, 1)]
    public function activateDeferredByNamespace(string $namespace): int
    {
        return $this->containerRegistryDeferredHookManager->activateDeferredByNamespace(
            $namespace,
            $this->activateEntry
        );
    }

    /**
     * Activate all deferred handlers whose hook name matches a wildcard pattern.
     *
     * The pattern must contain exactly one trailing asterisk with a literal
     * prefix of at least two characters, e.g. 'mail_*'. Already-active
     * handlers are silently skipped.
     * @api
     * @param string $pattern Wildcard hook-name pattern.
     * @return int Number of handlers activated.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_HOOK_PATTERN, 10, 1)]
    public function activateDeferredByHookPattern(string $pattern): int
    {
        return $this->containerRegistryDeferredHookManager->activateDeferredByHookPattern(
            $pattern,
            $this->activateEntry
        );
    }

    /**
     * Activate all deferred handlers carrying at least one tag matching any of
     * the given wildcard patterns.
     *
     * Each pattern is its own tag family to wipe: an entry matches when any of
     * its tags matches any pattern (union of families).
     * @api
     * @param array<string> $patterns Tag wildcard patterns.
     * @return int Number of handlers activated.
     */
    #[Filter(self::ACTIVATE_DEFERRED_BY_TAG_PATTERN, 10, 1)]
    public function activateDeferredByTagPattern(array $patterns): int
    {
        return $this->containerRegistryDeferredHookManager->activateDeferredByTagPattern(
            $patterns,
            $this->activateEntry
        );
    }
    #endregion

    #region deferred handlers unregisteration methods
    /**
     * Unregister a deferred hook using a first-class callable, array lookup,
     * or class-string identifier.
     * ! sweep all attribute attached to property or method
     * @example
     * ```php
     * $registry->unregisterDeferredByCallable($this->graphQL->setCacheHeader(...)); // FCC, resolver will normalize into [FQCN, member]
     * $registry->unregisterDeferredByCallable([$this, 'method']); // array callable
     * $registry->unregisterDeferredByCallable([$this, 'invocableObject']); // invocable object via property slot
     * $registry->unregisterDeferredByCallable(GraphQLService::class . '::setCacheHeader'); // string
     * $registry->unregisterDeferredByCallable($this); // instance its own __invoke
     * $propertyHook {
     *  get => $this->propertyHook ??= static fn() => true; // resolver will get `{closure:FQCN::$member::get():line}`
     * }
     * $registry->unregisterDeferredByCallable($this->propertyHook); // closure returned by PHP 8.4 property-hook getter lexical scope, resolver will try to reflect closure to get [closure scope class name] and [property name] from **closure declared site**, producing [FQCN, member].
     * ```
     * @note !object will be normalized as class-string
     * @param HookTargetResolve $target
     * @api
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_CALLABLE, 10, 1)]
    public function unregisterDeferredByCallable(callable|string|array $target): int
    {
        return $this->containerRegistryDeferredHookManager->unregisterDeferredByCallable($target);
    }

    /**
     * Unregister all deferred handlers for a specific WordPress hook name.
     * @api
     * @param string $hook WordPress hook name.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_HOOK, 10, 1)]
    public function unregisterDeferredByHook(string $hook): int
    {
        return $this->containerRegistryDeferredHookManager->unregisterDeferredByHook($hook);
    }

    /**
     * Unregister all deferred hooks belonging to a specific service class.
     * @api
     * @param class-string|object $class Fully qualified class name.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_CLASS, 10, 1)]
    public function unregisterDeferredByClass(string|object $class): int
    {
        return $this->containerRegistryDeferredHookManager->unregisterDeferredByClass(\is_object($class) ? get_class($class) : $class);
    }

    /**
     * Unregister all deferred hooks belonging to a service namespace.
     *
     * Only touches the deferred pool — active handlers are never affected.
     * @api
     * @param string $namespace Fully qualified namespace prefix.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_NAMESPACE, 10, 1)]
    public function unregisterDeferredByNamespace(string $namespace): int
    {
        return $this->containerRegistryDeferredHookManager->unregisterDeferredByNamespace($namespace);
    }

    /**
     * Unregister all deferred handlers carrying at least one of the given tags.
     *
     * Only touches the deferred pool — active handlers are never affected.
     * A hook matches when any of its tags intersects the query set.
     * @api
     * @param array<int, string|\BackedEnum> $tags Tag list to unregister.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_TAGS, 10, 1)]
    public function unregisterDeferredByTags(array $tags): int
    {
        return $this->containerRegistryDeferredHookManager->unregisterDeferredByTags(HookTagUtilities::normalizeTags($tags));
    }

    /**
     * Unregister all deferred handlers whose hook name matches a wildcard pattern.
     *
     * Only touches the deferred pool — active handlers are never affected.
     * @example ```php
     * $registry->unregisterDeferredByHookPattern('graphql_*')
     * ```
     * @api
     * @param string $pattern Wildcard hook-name pattern (see HookPattern).
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_HOOK_PATTERN, 10, 1)]
    public function unregisterDeferredByHookPattern(string $pattern): int
    {
        return $this->containerRegistryDeferredHookManager->unregisterDeferredByHookPattern($pattern);
    }

    /**
     * Unregister all deferred handlers carrying at least one tag matching any
     * of the given wildcard patterns.
     *
     * Only touches the deferred pool — active handlers are never affected.
     * @example ```php
     * $registry->unregisterDeferredByTagPattern(['graphql_*', 'theme_*', 'woocommerce_*'])
     * ```
     * @api
     * each entry in array is its own family to to unregister
     * @param array<string> $patterns Tag wildcard patterns.
     */
    #[Filter(self::UNREGISTER_DEFERRED_BY_TAG_PATTERN, 10, 1)]
    public function unregisterDeferredByTagPattern(array $patterns): int
    {
        return $this->containerRegistryDeferredHookManager->unregisterDeferredByTagPattern($patterns);
    }
    #endregion
    #region main handlers unregisteration methods
    /**
     * Unregister a registered hook via first-class callable, array lookup,
     * or class-string identifier.
     *
     * Sweeps every ACTIVE attribute attached to the resolved property or
     * method (all priorities/attributes of that member).
     *
     * ! Only touches the active pool — deferred entries are never swept and
     * ! will still activate when their trigger fires. Use
     * ! {@see ContainerRegistryDeferredHookManager::unregisterDeferredByCallable()}
     * ! (or unregisterDeferredByHook/ByClass/ByNamespace) for the deferred
     * ! pool.
     * @example
     * ```php
     * $registry->unregisterByCallable($this->graphQL->setCacheHeader(...)); // FCC, resolver will normalize into [FQCN, member]
     * $registry->unregisterByCallable([$this, 'method']); // array callable
     * $registry->unregisterByCallable([$this, 'invocableObject']); // invocable object via property slot
     * $registry->unregisterByCallable(GraphQLService::class . '::setCacheHeader'); // string
     * $registry->unregisterByCallable($this); // instance its own __invoke
     * $propertyHook {
     *  get => $this->propertyHook ??= static fn() => true; // resolver will get `{closure:FQCN::$member::get():line}`
     * }
     * $registry->unregisterByCallable($this->propertyHook); // closure returned by PHP 8.4 property-hook getter lexical scope, resolver will try to reflect closure to get [closure scope class name] and [property name] from **closure declared site**, producing [FQCN, member].
     * ```
     * @note !object will be normalized as class-string
     * @api
     * @param HookTargetResolve $target
     */
    #[Filter(self::UNREGISTER_BY_CALLABLE, 10, 1)]
    public function unregisterByCallable(callable|string|array $target): int
    {
        $keyCallable = $this->entriesIndexer->getCallable($this->resolverTarget->resolve($target));
        $entries = $this->entriesIndexer->byCallable[$keyCallable] ?? [];
        $snapshot = $this->handlers;
        $entryHandlers = [];
        foreach ($entries as $uniqueKey) {
            $entry = $snapshot[$uniqueKey] ?? null;
            if ($entry === null || $entry->releasedFromPool) continue;
            $entryHandlers[] = $entry;
        }
        unset($snapshot, $entry);
        return $this->removeActiveRecords($entryHandlers);
    }

    /**
     * Unregister all handlers for a specific WordPress hook name.
     * @api 
     * @param string $hook WordPress hook name.
     */
    #[Filter(self::UNREGISTER_BY_HOOK, 10, 1)]
    public function unregisterByHook(string $hook): int
    {
        $entries = $this->entriesIndexer->byHook[$hook] ?? [];
        $snapshot = $this->handlers;
        $entryHandlers = [];
        foreach ($entries as $uniqueKey) {
            $entry = $snapshot[$uniqueKey] ?? null;
            if ($entry === null || $entry->releasedFromPool) continue;
            $entryHandlers[] = $entry;
        }
        unset($snapshot, $entry);
        return $this->removeActiveRecords($entryHandlers);
    }

    /**
     * Unregister all hooks belonging to a specific service class.
     * @api
     * @param class-string|object $class Fully qualified class name.
     */
    #[Filter(self::UNREGISTER_BY_CLASS, 10, 1)]
    public function unregisterByClass(string|object $class): int
    {
        $className = \is_object($class) ? get_class($class) : $class;
        $entries = $this->entriesIndexer->byClass[$className] ?? [];
        $snapshot = $this->handlers;
        $entryHandlers = [];
        foreach ($entries as $uniqueKey) {
            $entry = $snapshot[$uniqueKey] ?? null;
            if ($entry === null || $entry->releasedFromPool) continue;
            $entryHandlers[] = $entry;
        }
        unset($snapshot, $entry);
        return $this->removeActiveRecords($entryHandlers);
    }

    /**
     * Unregister all active hooks belonging to a service namespace.
     *
     * Only touches the active pool — deferred handlers are never affected.
     * A class matches when it equals the namespace or starts with it followed
     * by a backslash, so 'App\Core' never matches 'App\CoreExtra\Foo'.
     * @api 
     * @param string $namespace Fully qualified namespace prefix.
     */
    #[Filter(self::UNREGISTER_BY_NAMESPACE, 10, 1)]
    public function unregisterByNamespace(string $namespace): int
    {
        $entries = $this->entriesIndexer->byNamespace[$namespace] ?? [];
        $snapshot = $this->handlers;
        $entryHandlers = [];
        foreach ($entries as $uniqueKey) {
            $entry = $snapshot[$uniqueKey] ?? null;
            if ($entry === null || $entry->releasedFromPool) continue;
            $entryHandlers[] = $entry;
        }
        unset($snapshot, $entry);
        return $this->removeActiveRecords($entryHandlers);
    }

    /**
     * Unregister all active handlers carrying at least one of the given tags.
     *
     * Only touches the active pool — deferred handlers are never affected.
     * A hook matches when any of its tags intersects the query set.
     * @api
     * @param array<int, string|\BackedEnum> $tags Tag list to unregister.
     */
    #[Filter(self::UNREGISTER_BY_TAGS, 10, 1)]
    public function unregisterByTags(array $tags): int
    {
        $tags = HookTagUtilities::normalizeTags($tags);
        if ($tags === []) {
            return 0;
        }
        $entries = $this->entriesIndexer->byTag ?? [];
        $snapshot = $this->handlers;
        $entryHandlers = [];
        foreach ($tags as $tag) {
            if (empty($entries[$tag])) {
                continue;
            }
            $keys = array_intersect_key($entries[$tag], $snapshot);
            foreach ($keys as $uniqueKey) {
                $entry = $snapshot[$uniqueKey] ?? null;
                if ($entry === null || $entry->releasedFromPool) continue;
                $entryHandlers[] = $entry;
            }
        }
        unset($snapshot, $entry);
        return $this->removeActiveRecords($entryHandlers);
    }

    /**
     * Unregister all active handlers whose hook name matches a wildcard pattern.
     *
     * Only touches the active pool — deferred handlers are never affected.
     * @example ```php
     * $registry->unregisterByHookPattern('graphql_*')
     * ```
     * @api
     * @param string $pattern Wildcard hook-name pattern (see HookPattern).
     */
    #[Filter(self::UNREGISTER_BY_HOOK_PATTERN, 10, 1)]
    public function unregisterByHookPattern(string $pattern): int
    {
        HookPattern::assertValid($pattern);
        $hooks = $this->entriesIndexer->byHook;
        $snapshot = $this->handlers;
        $entryHandlers = [];
        foreach ($hooks as $hook => $uniqueKeys) {
            foreach ($uniqueKeys as $uniqueKey) {
                if (!HookPattern::matches($hook, $pattern)) continue;
                $entry = $snapshot[$uniqueKey] ?? null;
                if ($entry === null || $entry->releasedFromPool) continue;
                $entryHandlers[] = $entry;
            }
        }
        unset($snapshot, $entry);
        return $this->removeActiveRecords($entryHandlers);
    }

    /**
     * Unregister all active handlers carrying at least one tag matching any of
     * the given wildcard patterns.
     *
     * Only touches the active pool — deferred handlers are never affected.
     * @example ```php
     * $registry->unregisterByTagPattern(['graphql_*', 'theme_*', 'woocommerce_*'])
     * ```
     * @api
     * each entry in array is its own family to to unregister
     * @param array<string> $patterns Tag wildcard patterns.
     */
    #[Filter(self::UNREGISTER_BY_TAG_PATTERN, 10, 1)]
    public function unregisterByTagPattern(array $patterns): int
    {
        if ($patterns === []) {
            return 0;
        }
        HookPattern::assertValidAll($patterns);
        $entries = $this->entriesIndexer->byTag;
        $snapshot = $this->handlers;
        $entryHandlers = [];
        foreach ($entries as $tag => $uniqueKeys) {
            $uniqueKeys = \array_intersect($uniqueKeys, array_keys($snapshot));
            foreach ($uniqueKeys as $uniqueKey) {
                $entry = $snapshot[$uniqueKey] ?? null;
                if ($entry === null || $entry->releasedFromPool || !HookPattern::matchesAny($entry->tags, $patterns)) continue;
                $entryHandlers[] = $entry;
            }
        }
        unset($snapshot, $entry);
        return $this->removeActiveRecords($entryHandlers);
    }
    #endregion

    public function updateSnapshotGlobalHookCount(): void
    {
        global $wp_filter;
        $this->snapshotNamedHookCount = \count($wp_filter);
    }


    /**
     * Callback provided to the ContainerRegistryDeferredHookManager: moves a deferred entry into
     * the active pool and registers it with WordPress.
     * @var ActivateEntry
     */
    private ?\Closure $activateEntry = null {
        get {
            if ($this->activateEntry !== null) return $this->activateEntry;
            $self = $this->self;
            return $this->activateEntry = static function (DeferredHookEntryHandler $deferredEntry) use ($self): bool {
                global $wp_filter;
                $registry = $self->get() ?? null;
                if ($registry === null) return false;

                /** @var \WeakMap<DeferredHookEntryHandler, object{
                 *  lock: bool,
                 *  transferred: bool,
                 *  activeEntry: ?WeakReference<ContainerRegistryHandlerEntry>,
                 * }> */
                static $deferredActivationGuard = new \WeakMap();
                $deferredActivationGuard[$deferredEntry] ??= new class($self, $deferredEntry->handler->label, __METHOD__) {
                    public bool $lock = false;
                    public bool $transferred = false;
                    /** @var WeakReference<ContainerRegistryHandlerEntry> */
                    public ?WeakReference $activeEntry = null;
                    /**
                     * @param WeakReference<WPHooksContainerRegistry> $registryRef
                     */
                    public function __construct(
                        private WeakReference $registryRef,
                        public readonly string $handlerLabel,
                        public readonly string $logLocation
                    ) {}

                    public function __destruct()
                    {
                        if (WPHooksContainerRegistry::$shutdownPhase) return;
                        $entry = $this->activeEntry?->get() ?? null;
                        $registry = $this->registryRef->get() ?? null;
                        if ($registry === null) return;
                        $logLocation = $this->logLocation . '::' . __FUNCTION__ . '()';

                        \Closure::bind(static function (WPHooksContainerRegistry $registry, ?ContainerRegistryHandlerEntry $entry, string $handlerLabel, string $logLocation) {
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
                $uniqueKey = $deferredEntry->toUniqueKey();

                if (isset($registry->handlers[$uniqueKey])) {
                    $registry->logger->warning(__METHOD__, 'Duplicate unique key detected, ignoring... ', [
                        'uniqueKey' => $uniqueKey,
                        'deferredEntryID' => \spl_object_id($deferredEntry),
                        'existingLiveRegistrationID' => \spl_object_id($registry->handlers[$uniqueKey]),
                        'invokerLabel' => $deferredEntry->handler->label
                    ]);
                    return false;
                }

                $entry = ContainerRegistryHandlerEntry::fromDeferredEntry($deferredEntry);
                $deferredActivationGuard[$deferredEntry]->activeEntry = $entry->self;

                try {
                    $deferredActivationGuard[$deferredEntry]->lock = true;
                    $registry->activationInProgress[$entry] = ($registry->activationInProgress[$entry] ?? 0) + 1;
                    $registry->handlers[$uniqueKey] = $entry;
                    $registry->entriesByInvokers[$entry->handler] = $entry->self;
                    $registry->entriesIndexer->setIndexes($entry);
                    $entry->setOnEntryRemovalCallback($registry->entryRemovalCommand);
                    $entry->register();
                    if ($entry->hasCallbackRegisteredOnWordpress()) $registry->wpHookDestructCommand[$wp_filter[$entry->hook]] ??= $registry->createWPHookDestructCommand($entry->hook);
                    /**
                     * Mark true regardless outcome, wordpress hook registration return type always true
                     * Registry forbid removal during activation, but Wordpress hook registry is still authoritative one, any mutation there must be respected.
                     */
                    return $deferredActivationGuard[$deferredEntry]->transferred = true;
                } finally {
                    --$registry->activationInProgress[$entry];
                    if (($registry->activationInProgress[$entry] ?? 0) === 0) $deferredActivationGuard[$deferredEntry]->lock = false;
                }
            };
        }
    }
    /**
     * @Internal remove a registration from the active pool after its
     * first fire (consume-on-any-evaluation). Idempotent.
     * OR
     * Invoker expired
     * @var (\Closure(HookInvoker $invoker, bool $invokerDied = false): void)
     */
    private ?\Closure $removeEntry = null {
        get {
            if ($this->removeEntry !== null) return $this->removeEntry;
            $self = $this->self;
            return $this->removeEntry = static function (HookInvoker $invoker, bool $invokerDied = false) use ($self) {
                $registry = $self->get() ?? null;
                if ($registry === null) return;
                $entry = null;

                /** @var \WeakMap<HookInvoker, int> */
                static $dispatchDepth = new \WeakMap();
                if (($dispatchDepth[$invoker] ?? 0) > 0) return; // prevent same invoker double re-entrancy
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

    /** @var ?\Closure(ContainerRegistryHandlerEntry $entry): void */
    private ?\Closure $entryRemovalCommand = null {
        get {
            if ($this->entryRemovalCommand !== null) return $this->entryRemovalCommand;
            $cleaner = $this->queuedHooksCleaner;
            $logger = $this->logger;
            $selfRef = $this->self;
            return $this->entryRemovalCommand = static function (ContainerRegistryHandlerEntry $entry) use ($selfRef, $cleaner, $logger): void {
                $registry = $selfRef->get();
                $cleaner->scheduleCleanUpCallback($entry);
                if ($registry === null) return;

                /**
                 * @var \WeakMap<ContainerRegistryHandlerEntry, object>
                 */
                static $finalizer = new \WeakMap();
                $finalizer[$entry] ??= new class($selfRef) {
                    /**
                     * @param \WeakReference<WPHooksContainerRegistry> $registryRef
                     */
                    public function __construct(private \WeakReference $registryRef) {}

                    public function __destruct()
                    {
                        $registry = $this->registryRef->get();
                        if ($registry === null) return;
                        $registry->reconcileBookkeeping(false);
                    }
                };

                $handler = $entry->handler;
                try {
                    $registry->unregistrationInProgress[$entry] = ($registry->unregistrationInProgress[$entry] ?? 0) + 1;
                    SharedUtils::isDevelopment() && $logger->debug(__METHOD__, "Removing container entry and its indexes: {$entry->invokerLabel}");
                    $registry->entriesIndexer->removeIndexes($entry);
                    unset($registry->handlers[$entry->toUniqueKey()]);
                    if ($handler !== null) unset($registry->entriesByInvokers[$handler]);
                } finally {
                    $registry->unregistrationInProgress[$entry]--;
                }
            };
        }
    }

    /**
     * Register hook registrations from the scanner.
     * Pre-builds HookInvoker instances and validates container existence.
     *
     * @param list<HookRegistration> $registrations
     */
    private function registerAll(array $registrations): void
    {
        global $wp_filter;
        $normalizeTagValue = HookTagUtilities::normalizeTagValue(...);
        /**
         * Attribute closures are templates shared by cached metadata. Fork them
         * per live registration so they never share closure static variable state.
         * @var \WeakMap<\Closure, array<int, \Closure>> $forks
         */
        $forks = new \WeakMap();
        foreach ($registrations as $reg) {
            $registration = $reg instanceof HookRegistration ? $reg : HookRegistration::fromArray($reg);

            if (!$this->container->has($registration->class)) {
                $this->logger->info(
                    __METHOD__,
                    'Skipping hook ' . ($registration->hook instanceof \Closure ? '(closure)' : $registration->hook . '::' . (string) $registration->priority)
                        . ' — class not in container: ' . $registration->class
                );
                continue;
            }
            try {
                $registrationHook = $registration->hook instanceof \Closure
                    ? $this->forkClosure($registration->hook, $registration, $forks)
                    : $registration->hook;
                $hookName = $this->planProvider->resolveHookName(
                    $registrationHook,
                    $registration->hookParams,
                    $registration->class . '::' . $registration->method,
                    $registration->class
                );
            } catch (\RuntimeException $e) {
                $this->logger->error(
                    __METHOD__,
                    'Skipping hook for ' . $registration->class . '::' . $registration->method
                        . ' on ' . ($registration->hook instanceof \Closure ? '(closure)' : $registration->hook . '::' . (string) $registration->priority)
                        . ' — ' . $e->getMessage()
                );
                continue;
            }

            if ($registration->deferRegisterUntilHook === null && $registration->deferRegister === false) {
                try {
                    $allowed = $this->planProvider->evaluateRegistrationGate(
                        $registration->registerIf instanceof \Closure ? $this->forkClosure($registration->registerIf, $registration, $forks) : $registration->registerIf,
                        $registration->registerIfParams,
                        $registration->class . '::' . $registration->method,
                        $registration->class
                    );
                } catch (\Throwable $e) {
                    $this->logger->error(
                        __METHOD__,
                        'Skipping hook for ' . $registration->class . '->' . $registration->method . ' on ' . $hookName . '::' . (string) $registration->priority . ' — error ' . $e->getMessage()
                    );
                    continue;
                }
                if (!$allowed) {
                    SharedUtils::isDevelopment() && $this->logger->info(
                        __METHOD__,
                        'Skipping hook ' . $registration->class . '->' . $registration->method . ' on ' . $hookName . '::' . (string) $registration->priority . ' — registerIf gate returned false.'
                    );
                    continue;
                }
            }

            // Resolve dynamic tags: the attribute accepts either a static tag
            // list or a single callable returning the full resolved list.
            // Entries are normalized to strings (string | string-backed enum).
            try {
                $tagCallable = $registration->tagCallable !== null
                    ? $this->forkClosure($registration->tagCallable, $registration, $forks)
                    : null;

                if ($tagCallable !== null) {
                    $resolvedTags = $this->planProvider->resolveTagCallable(
                        $tagCallable,
                        $registration->tagCallableParams ?? [],
                        $registration->class . '::' . $registration->method,
                        $registration->class
                    );
                } else {
                    $resolvedTags = $registration->tags;
                }

                $resolvedTags = array_map(
                    $normalizeTagValue,
                    $resolvedTags
                );
            } catch (\Throwable $e) {
                $this->logger->error(
                    __METHOD__,
                    'Skipping hook for ' . $registration->class . '->' . $registration->method . ' on ' . $hookName . '::' . (string) $registration->priority . ' — error ' . $e->getMessage()
                );
                continue;
            }

            [$handler, $entry] = $this->createHandlerAndEntry($registration, $hookName, $resolvedTags, $forks);

            if (!$registration->deferRegister && $registration->deferRegisterUntilHook === null && $entry instanceof ContainerRegistryHandlerEntry) {
                try {
                    $this->activationInProgress[$entry] = ($this->activationInProgress[$entry] ?? 0) + 1;
                    $this->entriesIndexer->setIndexes($entry);
                    $entry->setOnEntryRemovalCallback($this->entryRemovalCommand);
                    $this->entriesByInvokers[$entry->handler] = $entry->self;
                    $this->handlers[$entry->toUniqueKey()] = $entry->register();
                    if ($entry->hasCallbackRegisteredOnWordpress()) $this->wpHookDestructCommand[$wp_filter[$entry->hook]] ??= $this->createWPHookDestructCommand($entry->hook);
                } catch (\Throwable $e) {
                    $this->logger->error(
                        __METHOD__,
                        "Error registering {$entry->invokerLabel}",
                        [
                            'message' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                            'file' => $e->getFile(),
                            'line' => $e->getLine(),
                        ]
                    );
                    continue;
                } finally {
                    $this->activationInProgress[$entry]--;
                }
            } else {
                $deferUntil = $registration->deferRegisterUntilHook;
                if ($deferUntil instanceof \Closure) {
                    $deferUntil = $this->forkClosure($deferUntil, $registration, $forks);
                }

                $this->containerRegistryDeferredHookManager->deferRegistration(
                    $registration,
                    $entry,
                    $this->activateEntry,
                    $deferUntil,
                );
            }
        }
    }

    /**
     * Build a per-registration closure. The returned callable memoizes
     * one fork per metadata slot, so all evaluation points of the same
     * registration (registration gate, deferred gate, executeIf, cleanup)
     * share that registration's static state.
     * !Static variables declared inside closure, will be cloned per fork, and become unique/isolated per registration.
     *
     * @param \WeakMap<\Closure, array<int, \Closure>> $forks
     * @return \Closure
     */
    private function forkClosure(\Closure $template, HookRegistration $hookRegistration, \WeakMap $forks): \Closure
    {
        if (!isset($forks[$template])) $forks[$template] = [];
        return $forks[$template][\spl_object_id($hookRegistration)] ??= clone $template;
    }

    /**
     * @param \WeakMap<\Closure, array<int, \Closure>> $forks distinct closure static local storage per registration
     * @return array{HookInvoker, ContainerRegistryHandlerEntry|DeferredHookEntryHandler}
     */
    private function createHandlerAndEntry(
        HookRegistration $registration,
        string $hookName,
        array $resolvedTags,
        \WeakMap $forks,
    ): array {
        $registerIf =  $registration->registerIf instanceof \Closure ? $this->forkClosure($registration->registerIf, $registration, $forks) : null;
        $executeIf =  $registration->executeIf instanceof \Closure ? $this->forkClosure($registration->executeIf, $registration, $forks) : null;
        $onUnregisterDo =  $registration->onUnregisterDo instanceof \Closure ? $this->forkClosure($registration->onUnregisterDo, $registration, $forks) : null;
        $debugDeferredRegistration =  $registration->debugDeferredRegistration instanceof \Closure ? $this->forkClosure($registration->debugDeferredRegistration, $registration, $forks) : null;
        $debugLiveRegistration =  $registration->debugLiveRegistration instanceof \Closure ? $this->forkClosure($registration->debugLiveRegistration, $registration, $forks) : null;
        $debugLiveUnregistration =  $registration->debugLiveUnregistration instanceof \Closure ? $this->forkClosure($registration->debugLiveUnregistration, $registration, $forks) : null;

        $handler = $registration->target === 'method'
            ? HookInvoker::containerMethod(
                container: $this->container,
                planProvider: $this->planProvider,
                hookName: $hookName,
                priority: $registration->priority,
                class: $registration->class,
                method: $registration->method,
                visibility: $registration->visibility,
                type: $registration->type,
                acceptedArgs: $registration->acceptedArgs,
                executeIf: $executeIf,
                executeIfParams: $registration->executeIfParams,
                hookArgNames: $registration->hookArgs,
                once: $registration->once,
                onUnregisterDo: $onUnregisterDo,
                onUnregisterDoParams: $registration->onUnregisterDoParams,
                debugDeferredRegistration: $debugDeferredRegistration,
                debugDeferredRegistrationParams: $registration->debugDeferredRegistrationParams,
                debugLiveRegistration: $debugLiveRegistration,
                debugLiveRegistrationParams: $registration->debugLiveRegistrationParams,
                debugLiveUnregistration: $debugLiveUnregistration,
                debugLiveUnregistrationParams: $registration->debugLiveUnregistrationParams,
                logger: $this->logger,
            )
            : HookInvoker::containerProperty(
                container: $this->container,
                planProvider: $this->planProvider,
                hookName: $hookName,
                priority: $registration->priority,
                class: $registration->class,
                property: $registration->method,
                visibility: $registration->visibility,
                type: $registration->type,
                acceptedArgs: $registration->acceptedArgs,
                executeIf: $executeIf,
                executeIfParams: $registration->executeIfParams,
                hookArgNames: $registration->hookArgs,
                once: $registration->once,
                onUnregisterDo: $onUnregisterDo,
                onUnregisterDoParams: $registration->onUnregisterDoParams,
                debugDeferredRegistration: $debugDeferredRegistration,
                debugDeferredRegistrationParams: $registration->debugDeferredRegistrationParams,
                debugLiveRegistration: $debugLiveRegistration,
                debugLiveRegistrationParams: $registration->debugLiveRegistrationParams,
                debugLiveUnregistration: $debugLiveUnregistration,
                debugLiveUnregistrationParams: $registration->debugLiveUnregistrationParams,
                logger: $this->logger,
            );

        $entry = ($registration->deferRegister || $registration->deferRegisterUntilHook !== null) ?
            new DeferredHookEntryHandler(
                hook: $hookName,
                handler: $handler,
                type: $registration->type,
                priority: $registration->priority,
                acceptedArgs: $registration->acceptedArgs,
                tags: $resolvedTags,
                registerIf: $registerIf,
                registerIfParams: $registration->registerIfParams,
                executeIf: $executeIf,
                executeIfParams: $registration->executeIfParams,
                once: $registration->once,
                onUnregisterDo: $onUnregisterDo,
                onUnregisterDoParams: $registration->onUnregisterDoParams,
                key: HookKey::fromRegistration($registration),
                logger: $this->logger,
            ) : new ContainerRegistryHandlerEntry(
                hook: $hookName,
                key: HookKey::fromRegistration($registration),
                handler: $handler,
                type: $registration->type,
                priority: $registration->priority,
                acceptedArgs: $registration->acceptedArgs,
                tags: $resolvedTags,
                registerIf: $registerIf,
                registerIfParams: $registration->registerIfParams,
                executeIf: $executeIf,
                executeIfParams: $registration->executeIfParams,
                once: $registration->once,
                onUnregisterDo: $onUnregisterDo,
                onUnregisterDoParams: $registration->onUnregisterDoParams,
                logger: $this->logger,
            );

        $handler->setCleanupCallback($this->removeEntry);

        return [$handler, $entry];
    }

    /**
     * @param non-empty-string $hookName WP_Hook hook name
     */
    protected function createWPHookDestructCommand(string $hookName)
    {
        return new class($this->self, $hookName, __METHOD__ . '()') {
            /**
             * @param WeakReference<WPHooksContainerRegistry> $registryWeakRef
             */
            public function __construct(
                private WeakReference $registryWeakRef,
                public readonly string $hookName,
                private readonly string $logLocation
            ) {}
            public function __destruct()
            {
                global $wp_filter;
                $registry = $this->registryWeakRef->get();
                if ($registry === null || WPHooksContainerRegistry::$shutdownPhase) return;
                $logLocation = $this->logLocation . '::' . __FUNCTION__ . '()';
                // replaced?
                if (($wp_filter[$this->hookName] ?? null) instanceof \WP_Hook) {
                    /**
                     * @param self $sentinel `self` in closure refers to bounded class, not this anon class.
                     * But LSP lexical scope still treat as this anon class though, so full autocomplete still working.
                     */
                    $cb = $this->closureBindRegistry(static function (WPHooksContainerRegistry $registry, string $hookName, object $sentinel, string $logLocation) {
                        global $wp_filter;
                        $registry->reconcileBookkeeping(false);
                        $wpHook = $wp_filter[$hookName] ?? null;
                        if ($wpHook === null) return;
                        SharedUtils::isDevelopment() && $registry->logger->debug($logLocation, "WP_Hook object GC\'ed: Affected hook name: {$hookName}, but WP_Hook being re-added/replaced. Rehooking sentinel.");
                        $registry->wpHookDestructCommand[$wpHook] ??= clone $sentinel;
                    });
                    $cb($registry, $this->hookName, $this, $logLocation);
                    return;
                }

                $cb = $this->closureBindRegistry(static function (WPHooksContainerRegistry $registry, string $hookName, string $logLocation) {
                    $registry->reconcileBookkeeping(false);
                    SharedUtils::isDevelopment() && $registry->logger->debug($logLocation, "WP_Hook object GC\'ed: Affected hook name: {$hookName}", [
                        'backtrace' => WPHooksBacktrace::capture(),
                        'currentHookTimeline' => \current_filter()
                    ]);
                });
                $cb($registry, $this->hookName, $logLocation);
                $registry->updateSnapshotGlobalHookCount();
            }

            /**
             * @template T
             * @param T $callback
             * @param-closure-this WPHooksContainerRegistry $callback 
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


    /**
     * @param ContainerRegistryHandlerEntry[] $entries
     * @return int
     */
    private function removeActiveRecords(array &$entries): int
    {
        $removedCount = 0;
        if ($this->registrationsInProgress > 0) {
            $this->logger->warning(__METHOD__, "Cannot remove entries from pool - registry its `registerAll()` still booting up", [
                'backtrace' => WPHooksBacktrace::capture(),
                'currentHookTimeline' => \current_filter()
            ]);
            return $removedCount;
        }
        foreach ($entries as $idx => $entry) {
            try {
                if ($entry->releasedFromPool) continue;
                if (($this->activationInProgress[$entry] ?? 0) > 0) {
                    $this->logger->warning(__METHOD__, "Cannot unregister entry that currently in activation progress", [
                        'invokerLabel' => $entry->invokerLabel,
                        'backtrace' => WPHooksBacktrace::capture(),
                        'currentHookTimeline' => \current_filter()
                    ]);
                    continue;
                }

                if (($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                    $this->logger->warning(__METHOD__, "Cannot unregister entry that currently in unregistration process", [
                        'invokerLabel' => $entry->invokerLabel,
                        'backtrace' => WPHooksBacktrace::capture(),
                        'currentHookTimeline' => \current_filter()
                    ]);
                    continue;
                }

                try {
                    $this->unregistrationInProgress[$entry] = ($this->unregistrationInProgress[$entry] ?? 0) + 1;
                    $entry->releaseFromPool();
                    $removedCount++;
                } finally {
                    $this->unregistrationInProgress[$entry]--;
                }
            } finally {
                unset($entries[$idx]);
            }
        }
        return $removedCount;
    }
}
