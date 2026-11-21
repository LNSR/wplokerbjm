<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Handlers;

use WPLokerBJM\Core\Container\Support\WPHooks\Invoker\HookInvoker;
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\{HookLoggerInterface, NullHookLogger};
use WPLokerBJM\Core\Container\Support\WPHooks\Provider\WPHookPlanProvider;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Scheduler\DeferredScheduler;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Handlers\{ContainerRegistryHandlerEntry, RuntimeRegistryHandlerEntry};
use WPLokerBJM\Core\Container\Support\WPHooks\Trait\{HandlerEntryTrait, HandlerEntryUniqueKey};
use WPLokerBJM\Shared\Utilities\DataObject\AbstractDataObject;
use WPLokerBJM\Shared\Utilities\SharedUtils;
use WeakReference;
use WPLokerBJM\Core\Container\Support\WPHooks\Registrations\{HookRegistration, InstanceHookMetadata, HookKey};
use WPLokerBJM\Shared\Utilities\DataObject\TraitDataObject;

/*======================================================================
 | Deferred Hook metadata DTOs
 ======================================================================*/

/**
 * @phpstan-import-type HookType from HookRegistration
 * @phpstan-import-type CallablePlan from WPHookPlanProvider
 * @phpstan-type DeferredHookEntry array{
 *     hook: string,
 *     handler: HookInvoker,
 *     type: 'action'|'filter',
 *     priority: int,
 *     acceptedArgs: int,
 *     tags: ?array,
 *     registerIf: \Closure(...): bool,
 *     registerIfParams: CallablePlan,
 *     executeIf: \Closure(...): bool,
 *     executeIfParams: CallablePlan,
 *     once: bool,
 *     onUnregisterDo: \Closure(...): void,
 *     onUnregisterDoParams: CallablePlan,
 *     key: HookKey,
 *     instance: WeakReference<object>|null,
 *     onEntryRemovalCallback: (\Closure(static $entry): void)|null,
 * }>>
 */
final class DeferredHookEntryHandler
{
    /** @use TraitDataObject<DeferredHookEntry> */
    use TraitDataObject;
    use HandlerEntryUniqueKey;

    /**
     * Entry was removed from its deferred pool by the owning defer manager.
     */
    public private(set) bool $releasedFromPool = false;
    public static bool $shutdownPhase = false;
    public static bool $shutdownFunctionRegistered = false;
    /** @var WeakReference<static>  */
    public readonly WeakReference $self;
    /** @var WeakReference<DeferredScheduler>|null */
    protected ?WeakReference $schedulerRef = null;

    /**
     * @param DeferredHookEntry['hook'] $hook
     * @param DeferredHookEntry['handler'] $handler
     * @param DeferredHookEntry['type'] $type
     * @param DeferredHookEntry['priority'] $priority
     * @param DeferredHookEntry['acceptedArgs'] $acceptedArgs
     * @param DeferredHookEntry['tags'] $tags
     * @param DeferredHookEntry['registerIf'] $registerIf
     * @param DeferredHookEntry['registerIfParams'] $registerIfParams
     * @param DeferredHookEntry['executeIf'] $executeIf
     * @param DeferredHookEntry['executeIfParams'] $executeIfParams
     * @param DeferredHookEntry['once'] $once
     * @param DeferredHookEntry['onUnregisterDo'] $onUnregisterDo
     * @param DeferredHookEntry['onUnregisterDoParams'] $onUnregisterDoParams
     * @param DeferredHookEntry['key'] $key
     * @param DeferredHookEntry['instance'] $instance Exclusive for @see WPHooksInstanceRegistry owner
     * @param DeferredHookEntry['onEntryRemovalCallback'] $onEntryRemovalCallback
     */
    public function __construct(
        public readonly string $hook,
        public readonly HookInvoker $handler,
        public readonly string $type,
        public readonly int $priority,
        public readonly int $acceptedArgs,
        public readonly ?array $tags,
        public readonly ?\Closure $registerIf,
        public readonly array $registerIfParams,
        public readonly ?\Closure $executeIf,
        public readonly array $executeIfParams,
        public readonly bool $once,
        public readonly ?\Closure $onUnregisterDo,
        public readonly array $onUnregisterDoParams,
        public readonly HookKey $key,
        public readonly ?WeakReference $instance = null,
        private ?\Closure $onEntryRemovalCallback = null,
        public readonly HookLoggerInterface $logger = new NullHookLogger(),
    ) {
        $this->self = WeakReference::create($this);
        if (self::$shutdownFunctionRegistered) return;
        register_shutdown_function(static fn() => self::$shutdownPhase = true);
        self::$shutdownFunctionRegistered = true;
    }

    public function __destruct()
    {
        if (self::$shutdownPhase) return;
        $this->releaseFromPool();
        $this->schedulerRef?->get()?->schedulerHookActionCommand('remove');
    }

    /** @param DeferredHookEntry['onEntryRemovalCallback'] $callback */
    public function setOnEntryRemovalCallback(\Closure $callback): void
    {
        $this->onEntryRemovalCallback = $callback;
    }

    /**
     * Install scheduler reference to tied up its lifecycle with the entry
     * @param \WeakReference<DeferredScheduler> $schedulerRef
     * @return void
     */
    public function setScheduler(\WeakReference $schedulerRef): void
    {
        $this->schedulerRef = $schedulerRef;
    }

    /**
     * Mark the entry as formally removed from its deferred pool and run the
     * removal callback immediately.
     *
     * Idempotent: the destructor may call this again after a manager already
     * released the entry. Running the callback here (rather than only from
     * __destruct) removes the scheduler as soon as the pool drops the entry,
     * even if another caller still holds the entry object.
     */
    public function releaseFromPool(): void
    {
        if ($this->releasedFromPool) return;

        $this->releasedFromPool = true;

        $callback = $this->onEntryRemovalCallback;
        $this->onEntryRemovalCallback = null;

        if ($callback === null) {
            return;
        }

        try {
            $callback($this);
        } catch (\Throwable $e) {
            $this->logger->error(__METHOD__, 'Entry removal callback failed for ' . $this->handler->label, [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
    }

    public static function fromContainerRegistryHandlerEntry(ContainerRegistryHandlerEntry $entry): self
    {
        return new static(
            hook: $entry->hook,
            key: $entry->key,
            handler: $entry->handler,
            type: $entry->type,
            priority: $entry->priority,
            acceptedArgs: $entry->acceptedArgs,
            tags: $entry->tags,
            registerIf: $entry->registerIf,
            registerIfParams: $entry->registerIfParams,
            executeIf: $entry->executeIf,
            executeIfParams: $entry->executeIfParams,
            once: $entry->once,
            onUnregisterDo: $entry->onUnregisterDo,
            onUnregisterDoParams: $entry->onUnregisterDoParams,
            logger: $entry->logger,
        );
    }

    public static function fromRuntimeRegistryHandlerEntry(RuntimeRegistryHandlerEntry $entry): self
    {
        return new static(
            hook: $entry->hook,
            key: $entry->hookKey,
            handler: $entry->handler ?? null,
            type: $entry->type,
            priority: $entry->priority,
            acceptedArgs: $entry->acceptedArgs,
            tags: $entry->tags,
            registerIf: $entry->registerIf,
            registerIfParams: $entry->registerIfParams,
            executeIf: $entry->executeIf,
            executeIfParams: $entry->executeIfParams,
            once: $entry->once,
            onUnregisterDo: $entry->onUnregisterDo,
            onUnregisterDoParams: $entry->onUnregisterDoParams,
            instance: $entry->owner,
            logger: $entry->logger,
        );
    }
}
