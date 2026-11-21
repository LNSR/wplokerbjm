<?php

namespace WPLokerBJM\Core\Container\Support\WPHooks\Janitor;

use WPLokerBJM\Core\Container\Support\WPHooks\Debug\UnregistrationSource;
use WPLokerBJM\Core\Container\Support\WPHooks\Invoker\HookInvoker;
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\{HookLoggerInterface, NullHookLogger};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Handlers\{ContainerRegistryHandlerEntry, RuntimeRegistryHandlerEntry};
use WPLokerBJM\Shared\Utilities\SharedUtils;
use WeakReference;

/**
 * Skip unregister hook while still in the same callback stack
 * 
 * Skip the WordPress-side removal while the hook is being dispatched:
 * self removal during dispatch corrupts WP_Hook's iteration
 * (resort_active_iterations skips the immediately-following priority).
 * The consumed flag already prevents re-firing, so the callback can
 * safely linger in $wp_filter until the next invoker order or or 'all' hook.
 * @link https://core.trac.wordpress.org/ticket/64653
 */
class QueuedHooksCleaner
{
    public bool $schedulerCleanerDispatched { get => $this->scheduler?->schedulerCleanerDispatched ?? false; }
    public function __construct(
        private readonly HookLoggerInterface $logger = new NullHookLogger(),
    ) {}

    public function scheduleCleanUpCallback(ContainerRegistryHandlerEntry|RuntimeRegistryHandlerEntry $entry): void
    {
        if ($entry->handler === null) return;
        $handler = $entry->handler;
        $hasCallbackRegistered = $entry->hasCallbackRegisteredOnWordpress();
        switch ($entry->isCurrentlyExecuting() && $hasCallbackRegistered) {
            case true:
                $this->scheduler::$queuedRemovalEntry[$handler] = $entry;
                /**
                 * 'all' hook is the only place inbetween end of last priority hook stack and beginning of new named hook dispatch(when do_action/apply_filters are called).
                 */
                !$this->scheduler->schedulerCleanerDispatched && $this->scheduler->allHookActionCommand('add');
                break;
            default:
                $result = $entry->unregister(UnregistrationSource::Cleaner);
                if ($result) {
                    SharedUtils::isDevelopment() && $this->logger->debug(static::class, 'Handler cleaned immediately: ', [
                        'InvokerLabel' => $handler->label,
                        'CurrentHookContext' => current_filter(),
                        'resultUnregistration' => $result,
                        'hasCallbackRegisteredOnWordpress' => $hasCallbackRegistered,
                    ]);
                } else {
                    $this->scheduler::$queuedRemovalEntry[$handler] = $entry;
                    !$this->scheduler->schedulerCleanerDispatched && $this->scheduler->allHookActionCommand('add');
                }
                break;
        }

        /**
         * This is ideal for sequential adjacent `once` priorities on the same hook:
         * wipe the previous priority's callback at the next priority, closing the
         * re-entrancy window even though the invoker is already logically guarded.
         */
        ($this->scheduler)($handler);
    }

    /**
     * Remove cleaner its scheduler at safe point.
     */
    public function removeCleanerItsScheduler(): bool
    {
        if (!$this->schedulerCleanerDispatched || $this->scheduler::$queuedRemovalEntry->count() > 0) return false;
        return $this->scheduler?->allHookActionCommand('remove') ?? false;
    }

    /** 
     * @var class@anonymous::class
     * Independent scheduler to prevent reference cycle back to cleaner.
     * *Scheduler should be able to independently finish removing its queued callback removal entries at safe point despite cleaner GC-ed.
     */
    public protected(set) ?object $scheduler = null {
        get {
            /**
             * @suppresswarnings (PHP6608)
             */
            return $this->scheduler ??= new class($this->logger, __METHOD__ . '()', WeakReference::create($this)) {
                /** @var \WeakMap<HookInvoker, ContainerRegistryHandlerEntry|RuntimeRegistryHandlerEntry> */
                public static \WeakMap $queuedRemovalEntry;
                public private(set) bool $schedulerCleanerDispatched = false;
                public const int HOOK_PRIORITY = \PHP_INT_MIN;
                /** @var \WeakMap<static, int> */
                private static \WeakMap $dispatchDepth;

                /**
                 * @param WeakReference<QueuedHooksCleaner> $cleanerWeakRef
                 */
                public function __construct(
                    private HookLoggerInterface $logger,
                    public readonly string $outerGetterLabel,
                    private readonly WeakReference $cleanerWeakRef,
                ) {
                    self::$queuedRemovalEntry ??= new \WeakMap();
                    self::$dispatchDepth ??= new \WeakMap();
                }

                public function __invoke(mixed ...$args): void
                {
                    /**
                     * Prevent global re-entrancy on 'all' and wipe previous dead cleaner.
                     */
                    $hasGlobalReentrancy = false;
                    foreach (self::$dispatchDepth as $self => $depth) {
                        if ($self->cleanerWeakRef->get() === null && $self !== $this && $self->allHookActionCommand('has')) {
                            $removeResult = $self->allHookActionCommand('remove');
                            if ($removeResult) unset(self::$dispatchDepth[$self]);
                        };

                        if ($depth > 0) $hasGlobalReentrancy = true;
                    }

                    if ($hasGlobalReentrancy) return;

                    $invoker = null;
                    if (
                        \array_key_exists(0, $args)
                        && $args[0] instanceof HookInvoker
                    ) {
                        $invoker = $args[0];
                    }

                    if (\count(self::$queuedRemovalEntry) === 0) {
                        if ($invoker instanceof HookInvoker && ($this->allHookActionCommand('has') || $this->cleanerWeakRef->get() === null)) {
                            $this->allHookActionCommand('remove');
                        }
                        return;
                    }

                    try {
                        self::$dispatchDepth[$this] = (self::$dispatchDepth[$this] ?? 0) + 1;
                        foreach (self::$queuedRemovalEntry as $ivk => $entry) {
                            if (
                                $entry->isCurrentlyExecuting() &&
                                ($invoker instanceof HookInvoker && $ivk === $invoker)
                            ) {
                                continue;
                            }
                            $hasCallbackRegistered = $entry->hasCallbackRegisteredOnWordpress();
                            $result = $entry->unregister(UnregistrationSource::Cleaner);
                            $failureCount = $entry->unregistrationFailureCount;
                            SharedUtils::isDevelopment() && $this->logger->debug($this->outerGetterLabel . '::' . __FUNCTION__, 'Handler cleaned at: ', [
                                'CleanedEntryHandler' => $ivk->label,
                                'CleanedAtInvokersLabel' => $invoker?->label
                                    ? "via {$invoker?->label} (" . ($invoker?->isDestructed ? 'via destructor' : 'via cleanup') . ")"
                                    : 'all-hook scheduler',
                                'unregistrationFailureCount' => $failureCount,
                                'hasCallbackRegisteredOnWordpressBeforeClean' => $hasCallbackRegistered,
                                'CurrentHookContext' => \current_filter(),
                                'resultUnregistration' => $result,
                            ]);
                            if ($result || !$hasCallbackRegistered) {
                                unset(self::$queuedRemovalEntry[$ivk]);
                            }
                        }
                        if (\count(self::$queuedRemovalEntry) !== 0) return;
                        /**
                         * remove 'all' scheduler outside its own hook dispatch, happen on next 'once' invoker removal('all' hook acceptedArgs is 0 here).
                         * 'all' hook implementation didn't array_pop hook from $wp_current_filter when 'all' hook is self-removing, causing stale $wp_current_filter and false positive.
                         */
                        if ($invoker instanceof HookInvoker && ($this->allHookActionCommand('has') || $this->cleanerWeakRef->get() === null)) {
                            $this->allHookActionCommand('remove');
                        }
                    } finally {
                        self::$dispatchDepth[$this]--;
                    }
                }
                /** 
                 * @param 'add'|'remove'|'has' $command 
                 * @return bool
                 * */
                public function allHookActionCommand(string $command): bool
                {
                    switch ($command) {
                        case 'add':
                            return $this->schedulerCleanerDispatched = \add_action('all', $this, self::HOOK_PRIORITY, 0);
                        case 'remove':
                            $result = \remove_action('all', $this, self::HOOK_PRIORITY);
                            if (!$result) return $result;
                            $this->schedulerCleanerDispatched = false;
                            return $result;
                        case 'has':
                            return $this->schedulerCleanerDispatched = \has_action('all', $this, self::HOOK_PRIORITY);
                        default:
                            throw new \InvalidArgumentException('Argument $command only allow add, remove, has but got: ' . $command);
                    }
                }
            };
        }
    }
}
