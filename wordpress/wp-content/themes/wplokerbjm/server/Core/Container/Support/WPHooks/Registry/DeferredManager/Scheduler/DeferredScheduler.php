<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Scheduler;

use WPLokerBJM\Core\Container\Support\WPHooks\Registry\{WPHooksContainerRegistry, WPHooksInstanceRegistry};
use WPLokerBJM\Core\Container\Support\WPHooks\Trait\DeferredHooksTrait;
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
                'releasedFromPool' => $entry?->releasedFromPool,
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
        $priority = \PHP_INT_MIN;
        switch ($command) {
            case 'add':
                return (bool) \add_filter($this->triggerHook, $this, $priority, 1);
            case 'remove':
                return (bool) \remove_filter($this->triggerHook, $this, $priority);
            case 'has':
                return (bool) \has_filter($this->triggerHook, $this, $priority);
            default:
                throw new \InvalidArgumentException('Argument $command only allow add, remove, has but got: ' . $command);
        }
    }

    protected function createWPHookDestructCommand(string $hookName, ?\Closure $extraCallback = null): object
    {
        return new class($this->self, $hookName, $extraCallback) {
            /**
             * @param \WeakReference<DeferredScheduler> $schedulerWeakRef
             */
            public function __construct(
                private \WeakReference $schedulerWeakRef,
                private string $hookName,
                private ?\Closure $extraCallback = null
            ) {}
            public function __destruct()
            {
                $scheduler = $this->schedulerWeakRef->get();
                if ($scheduler === null) return;

                $cb = $this->closureBindScheduler(static function (DeferredScheduler $deferredScheduler) {
                    $deferredScheduler->schedulerHookActionCommand('remove');
                    $deferredScheduler->guard->warnIfLost();
                });
                $cb($scheduler);

                \is_callable($this->extraCallback) && ($this->extraCallback)();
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
