<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Scheduler;

use WPLokerBJM\Core\Container\Support\WPHooks\Abstract\ModuleHookMetadata;
use WPLokerBJM\Core\Container\Support\WPHooks\Debug\WPHooksBacktrace;
use WeakReference;
use WPLokerBJM\Core\Container\Support\WPHooks\Debug\RemovalTrace;
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\HookLoggerInterface;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Handlers\DeferredHookEntryHandler;
use WPLokerBJM\Shared\Utilities\SharedUtils;

/**
 * Reports a deferred hook scheduler that disappears without a formal release.
 *
 * The guard is retained by the scheduler callback. When that callback is
 * destroyed, the guard checks whether the deferred entry is still waiting in
 * its pool. If it is, and the scheduler is no longer present in WordPress,
 * removal came from outside the defer manager.
 *
 * @internal
 */
final class DeferredSchedulerGuard
{
    public static bool $shutdownPhase = false;
    public static bool $shutdownFunctionRegistered = false;
    private bool $warned = false;
    /** @var WeakReference<DeferredSchedulerGuard> $weakSelf */
    private WeakReference $weakSelf;

    /**
     * @param WeakReference<DeferredScheduler> $callbackRef
     * @param HookLoggerInterface $logger
     * @param WeakReference<DeferredHookEntryHandler> $entryRef
     * @param string $triggerHook
     * @param string $deferredKey
     */
    public function __construct(
        private WeakReference $callbackRef,
        private readonly HookLoggerInterface $logger,
        private readonly WeakReference $entryRef,
        private readonly string $triggerHook,
        private readonly string $deferredKey,
    ) {
        if (!self::$shutdownFunctionRegistered) {
            \register_shutdown_function(static function (): void {
                self::$shutdownPhase = true;
            });
            self::$shutdownFunctionRegistered = true;
        }
        $this->weakSelf = $weakSelf = WeakReference::create($this);
        \register_shutdown_function(static fn() => $weakSelf->get()?->warnIfLost());
    }

    public function __destruct()
    {
        if (self::$shutdownPhase) {
            return;
        }

        $this->warnIfLost();
    }

    public function warnIfLost(): void
    {
        if ($this->warned) {
            return;
        }

        $entry = $this->entryRef->get();
        if (!$entry instanceof DeferredHookEntryHandler) {
            return;
        }

        if ($entry->releasedFromPool) {
            return;
        }

        // Owner-scoped entries are formally released when the owner is gone.
        if ($entry->instance !== null && $entry->instance->get() === null) {
            return;
        }

        $callback = $this->callbackRef->get();
        if ($callback instanceof DeferredScheduler && $callback->schedulerHookActionCommand('has')) {
            return;
        }

        $this->warned = true;

        $owner = $entry->instance?->get();
        $context = [
            'invokerLabel' => $entry->handler->label,
            'deferredKey' => $this->deferredKey,
            'deferredHook' => $entry->hook,
            'priority' => $entry->priority,
            'triggerHook' => $this->triggerHook,
            'ownerClass' => $owner !== null ? ($owner instanceof ModuleHookMetadata ? $owner->ownershipPath : $owner::class) : null,
            'entryStillPooled' => true,
            'schedulerPresent' => false,
            'currentHookTimeline' => \current_filter()
        ];

        if (SharedUtils::isDevelopment()) {
            $context['removalTrace'] = WPHooksBacktrace::capture();
        }

        $this->logger->warning(__METHOD__, 'Deferred hook scheduler was removed unexpectedly by a third party, deferred entry left dormant for manual activation.', $context);
    }
}
