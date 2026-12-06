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
    private WeakReference $self;
    /** @var WeakReference<DeferredHookEntryHandler> */
    private DeferredSchedulerGuard $guard; // sole owner holder
    private int $dispatchDepth = 0;
    public private(set) int $attemptCount = 0;
    public readonly string $deferredKey;

    /**
     * @param WeakReference<DeferredHookEntryHandler> $entry
     * @param ActivationCommand $activationCommand from Defer Manager
     * @param (\Closure(DeferredHookEntryHandler): void)|null $onEntryRemoval deferred manager its deferred handler
     * @param ActivateEntry&ActivateRuntimeEntry $activateEntry registry its passed activation capability
     */
    public function __construct(
        private readonly HookLoggerInterface $logger,
        private readonly string $triggerHook,
        private readonly WeakReference $entry,
        private readonly \Closure $activationCommand,
        private readonly \Closure $activateEntry,
        private readonly ?\Closure $onEntryRemoval = null,
    ) {
        $this->self = WeakReference::create($this);
        $this->deferredKey = $entry->get()->toUniqueKey();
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
        $entry = $this->entry->get();
        if (!$entry instanceof DeferredHookEntryHandler) {
            return;
        }

        $weakCallback = $this->self;
        $this->schedulerHookActionCommand('add');
        $this->guard = $guard = new DeferredSchedulerGuard(
            $weakCallback,
            $this->logger,
            $this->entry,
            $this->triggerHook,
            $this->deferredKey,
        );

        $onEntryRemoval = $this->onEntryRemoval;
        $entry->setOnEntryRemovalCallback(static function (DeferredHookEntryHandler $entry) use ($weakCallback, $onEntryRemoval): void {
            $callback = $weakCallback->get();
            $callback?->schedulerHookActionCommand('remove');
            if ($onEntryRemoval !== null) $onEntryRemoval($entry);
        });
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
}
