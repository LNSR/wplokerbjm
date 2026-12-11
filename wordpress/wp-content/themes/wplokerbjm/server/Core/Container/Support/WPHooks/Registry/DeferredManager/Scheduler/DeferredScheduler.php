<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Scheduler;

use WPLokerBJM\Core\Container\Support\WPHooks\Abstract\ModuleHookMetadata;
use WPLokerBJM\Core\Container\Support\WPHooks\Debug\WPHooksBacktrace;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\{WPHooksContainerRegistry, WPHooksInstanceRegistry};
use WPLokerBJM\Core\Container\Support\WPHooks\Trait\{DeferredHooksTrait, HandlerEntryTrait};
use WPLokerBJM\Shared\Log\Logger;
use WPLokerBJM\Shared\Utilities\SharedUtils;
use WeakReference;
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\HookLoggerInterface;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Handlers\DeferredHookEntryHandler;

/**
 * One-shot `deferRegisterUntilHook` scheduler.
 *
 * The scheduler attaches a filter at `PHP_INT_MIN`, activates the entry on the
 * first trigger dispatch, and removes itself. It deliberately keeps only weak
 * references to the entry and callback so the guard can detect a third-party
 * removal while the entry is still pooled.
 * @phpstan-import-type ActivateEntry from WPHooksContainerRegistry
 * @phpstan-import-type ActivateRuntimeEntry from WPHooksInstanceRegistry
 * @phpstan-import-type ActivationCommand from DeferredHooksTrait
 * @internal
 */
final class DeferredScheduler
{
    /** @var WeakReference<static> */
    protected WeakReference $self;
    /** @var WeakReference<DeferredHookEntryHandler> */
    protected DeferredSchedulerGuard $guard; // sole owner holder
    public protected(set) int $dispatchDepth = 0;
    public protected(set) int $attemptCount = 0;
    public readonly string $deferredKey;
    public readonly int $priority;
    /**
     * Indirectly trigger our own __destruct when WP_Hook object were GC'ed
     * Scenario where 3rd party plugin retain our handler's invoker refcount but not the WP_Hook object itself
     * When the value of this weakmap GC-ed it will trigger reconciliation from __destruct.
     * Normally 3rd party plugin may just do remove_all_*() instead bother searching our invoker in global.
     * @var \WeakMap<\WP_Hook, object>
     */
    protected \WeakMap $wpHookDestructCommand;

    /**
     * @param WeakReference<DeferredHookEntryHandler> $entry
     * @param ActivationCommand $activationCommand from Defer Manager
     * @param (\Closure(DeferredHookEntryHandler): void)|null $onEntryRemoval deferred manager its deferred handler
     * @param ActivateEntry&ActivateRuntimeEntry $activateEntry registry its passed activation capability
     */
    public function __construct(
        private readonly HookLoggerInterface $logger,
        public readonly string $triggerHook,
        private readonly WeakReference $entry,
        private readonly \Closure $activationCommand,
        private readonly \Closure $activateEntry,
        private readonly ?\Closure $onEntryRemoval = null,
    ) {
        $this->self = WeakReference::create($this);
        $this->deferredKey = $entry->get()->toUniqueKey();
        $this->wpHookDestructCommand = new \WeakMap();
        $this->priority = \PHP_INT_MIN;
        $this->attach();
    }

    public function __invoke(mixed $value = null): mixed
    {
        if ($this->dispatchDepth > 0) return $value;
        try {
            $this->dispatchDepth++;
            ++$this->attemptCount;
            $entry = $this->entry->get();
            if (!$entry instanceof DeferredHookEntryHandler) {
                $this->schedulerHookActionCommand('remove');
                return $value;
            }

            if (($this->activationCommand)($this->deferredKey, $this->activateEntry, $entry->instance?->get()) === 0) {
                return $value;
            }

            $this->schedulerHookActionCommand('remove');
            return $value;
        } finally {
            SharedUtils::isDevelopment() && $this->logger->debug(__METHOD__, "Attempt to activate {$entry?->handler->label} from scheduler on hook: {$this->triggerHook}", [
                'releasedFromPool' => $entry?->releasedFromPool ?? true,
                'attemptCount' => $this->attemptCount,
            ]);
            $this->dispatchDepth--;
        }
    }

    private function attach(): void
    {
        global $wp_filter;
        $entry = $this->entry->get();
        if (!$entry instanceof DeferredHookEntryHandler) {
            return;
        }

        $self = $this->self;
        $this->schedulerHookActionCommand('add');
        $this->guard = $guard = new DeferredSchedulerGuard(
            $self,
            $this->logger,
            $this->entry,
            $this->triggerHook,
            $this->deferredKey,
        );

        $onEntryRemoval = $this->onEntryRemoval;
        $entry->setOnEntryRemovalCallback(static function (DeferredHookEntryHandler $entry) use ($self, $onEntryRemoval): void {
            $self->get()?->schedulerHookActionCommand('remove');
            if ($onEntryRemoval !== null) $onEntryRemoval($entry);
        });
        $this->wpHookDestructCommand[$wp_filter[$this->triggerHook]] = $this->createWPHookDestructCommand($this->triggerHook);
    }

    /** 
     * @param 'add'|'remove'|'has' $command 
     * @return bool
     * */
    public function schedulerHookActionCommand(string $command): bool
    {
        switch ($command) {
            case 'add':
                return (bool) \add_filter($this->triggerHook, $this, $this->priority, 1);
            case 'remove':
                return (bool) \remove_filter($this->triggerHook, $this, $this->priority);
            case 'has':
                return (bool) \has_filter($this->triggerHook, $this, $this->priority);
            default:
                throw new \InvalidArgumentException('Argument $command only allow add, remove, has but got: ' . $command);
        }
    }

    protected function createWPHookDestructCommand(string $hookName, ?\Closure &$extraCallback = null): object
    {
        $this->installPrioritySentinel($hookName, $extraCallback);
        return new class($this->self, $hookName, __METHOD__ . '()', $extraCallback) {
            public private(set) int $cloneCount = 0;
            /**
             * @param \WeakReference<DeferredScheduler> $schedulerWeakRef
             */
            public function __construct(
                private \WeakReference $schedulerWeakRef,
                public readonly string $hookName,
                public readonly string $logLocation,
                private ?\Closure &$extraCallback = null
            ) {}
            public function __destruct()
            {
                global $wp_filter;
                $scheduler = $this->schedulerWeakRef->get();
                if ($scheduler === null || DeferredSchedulerGuard::$shutdownPhase) return;
                $logLocation = $this->logLocation . '::' . __FUNCTION__ . '()';
                if (($wp_filter[$this->hookName] ?? null) instanceof \WP_Hook) {
                    /**
                     * @param self $sentinel `self` in closure refers to bounded class, not this anon class.
                     * But LSP lexical scope still treat as this anon class though, so full autocomplete still working.
                     * @return self
                     */
                    $cb = $this->closureBindScheduler(static function (DeferredScheduler $scheduler, string $hookName, object $sentinel) use ($logLocation) {
                        global $wp_filter;
                        SharedUtils::isDevelopment() && $scheduler->logger->debug($logLocation, "WP_Hook object GC\'ed: Affected hook name: {$hookName}, but WP_Hook being re-added/replaced. Rehooking DeferredScheduler its sentinel.", [
                            'backtrace' => WPHooksBackTrace::capture(),
                            'currentHookTimeline' => \current_filter()
                        ]);
                        return $scheduler->wpHookDestructCommand[$wp_filter[$hookName]] ??= clone $sentinel;
                    });
                    $cb($scheduler, $this->hookName, $this);
                    return;
                }

                $cb = $this->closureBindScheduler(static function (DeferredScheduler $deferredScheduler) use ($logLocation) {
                    $deferredScheduler->schedulerHookActionCommand('remove');
                    $deferredScheduler->guard->warnIfLost();
                });
                $cb($scheduler);
                \is_callable($this->extraCallback) && ($this->extraCallback)();
                $this->extraCallback = null;
                unset($this->extraCallback);
            }

            public function __clone(): void
            {
                ++$this->cloneCount;
            }

            /**
             * @template T
             * @param T $callback 
             * @return T
             * @param-closure-this DeferredScheduler $callback 
             */
            private function closureBindScheduler(\Closure $callback): ?\Closure
            {
                $scheduler = $this->schedulerWeakRef->get();
                if (!$scheduler) return null;
                return \Closure::bind($callback, null, $scheduler);
            }
        };
    }

    private function installPrioritySentinel(string $hookName, ?\Closure &$extraCallback = null): void
    {
        global $wp_filter;
        $wpHook = $wp_filter[$hookName];
        $uniqueId = null;
        $callbacks = &$wpHook->callbacks;
        if (!\function_exists('_wp_filter_build_unique_id')) {
            foreach ($callbacks[$this->priority] as $idx => $callback) {
                if ($callback['function'] === $this) {
                    $uniqueId = $idx;
                    break;
                }
            }
        } else {
            $uniqueId = \_wp_filter_build_unique_id($hookName, $this, $this->priority);
        }

        if ($uniqueId === null) return;

        /** @see HandlerEntryTrait same key 'wphooks_entry_sentinel' */
        $callbacks[$this->priority][$uniqueId]['wphooks_entry_sentinel'] ??= new class($this->self, $hookName, __METHOD__ . '()', $extraCallback) {
            /**
             * @param \WeakReference<DeferredScheduler> $schedulerWeakRef
             */
            public function __construct(
                private \WeakReference $schedulerWeakRef,
                public readonly string $hookName,
                public readonly string $logLocation,
                private ?\Closure &$extraCallback = null
            ) {}
            public function __destruct()
            {
                global $wp_filter;
                $scheduler = $this->schedulerWeakRef->get();
                if ($scheduler === null || DeferredSchedulerGuard::$shutdownPhase) return;
                $logLocation = $this->logLocation . '::' . __FUNCTION__ . '()';
                if (($wp_filter[$this->hookName] ?? null) instanceof \WP_Hook && $scheduler->schedulerHookActionCommand('has')) {
                    $cb = $this->closureBindScheduler(static function (DeferredScheduler $scheduler, string $hookName, ?\Closure &$extraCallback = null) use ($logLocation) {
                        (void) $scheduler->installPrioritySentinel($hookName, $extraCallback);
                        $entry = $scheduler->entry->get();
                        $owner = $entry->instance?->get() ?? null;
                        SharedUtils::isDevelopment() && $scheduler->logger->debug($logLocation, "DeferredScheduler sentinel re-installed for: {$entry->handler->label}", [
                            'invokerLabel' => $entry->handler->label,
                            'deferredKey' => $scheduler->deferredKey,
                            'deferredHook' => $entry->hook,
                            'priority' => $entry->priority,
                            'triggerHook' => $scheduler->triggerHook,
                            'ownerClass' => $owner !== null ? ($owner instanceof ModuleHookMetadata ? $owner->ownershipPath : $owner::class) : null,
                            'entryStillPooled' => $entry->releasedFromPool,
                            'schedulerPresent' => true,
                            'currentHookTimeline' => \current_filter()
                        ]);
                    });
                    // plugin may copy array without sentinel, so we need to install it again
                    $cb($scheduler, $this->hookName, $this->extraCallback);
                    return;
                }

                $cb = $this->closureBindScheduler(static function (DeferredScheduler $deferredScheduler) use ($logLocation) {
                    $entry = $deferredScheduler->entry->get();
                    $deferredScheduler->schedulerHookActionCommand('remove');
                    $deferredScheduler->guard->warnIfLost();
                    $owner = $entry->instance?->get() ?? null;
                    SharedUtils::isDevelopment() && $deferredScheduler->logger->debug($logLocation, 'DeferredScheduler sentinel GC\'ed for: ' . $entry->handler->label, [
                        'invokerLabel' => $entry->handler->label,
                        'deferredKey' => $deferredScheduler->deferredKey,
                        'deferredHook' => $entry->hook,
                        'priority' => $entry->priority,
                        'triggerHook' => $deferredScheduler->triggerHook,
                        'ownerClass' => $owner !== null ? ($owner instanceof ModuleHookMetadata ? $owner->ownershipPath : $owner::class) : null,
                        'entryStillPooled' => $entry->releasedFromPool,
                        'schedulerPresent' => false,
                        'currentHookTimeline' => \current_filter()
                    ]);
                });

                $cb($scheduler);
                \is_callable($this->extraCallback) && ($this->extraCallback)();
                $this->extraCallback = null;
                unset($this->extraCallback);
            }


            /**
             * @template T
             * @param T $callback 
             * @return T
             * @param-closure-this DeferredScheduler $callback 
             */
            private function closureBindScheduler(\Closure $callback): ?\Closure
            {
                $scheduler = $this->schedulerWeakRef->get();
                if (!$scheduler) return null;
                return \Closure::bind($callback, null, $scheduler);
            }
        };
    }
}
