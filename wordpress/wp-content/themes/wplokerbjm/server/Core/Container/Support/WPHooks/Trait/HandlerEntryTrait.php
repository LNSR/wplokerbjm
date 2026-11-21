<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Trait;

use WPLokerBJM\Core\Container\Support\WPHooks\Debug\{LiveDebugPhase, WPHooksBacktrace};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\WPHooksInstanceRegistry;
use WeakReference;
use WPLokerBJM\Core\Container\Support\WPHooks\Debug\{
    LiveUnregistrationPhase,
    LiveUnregistrationResultDTO,
    UnregistrationSource,
};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Handlers\{
    RuntimeRegistryHandlerEntry,
    ContainerRegistryHandlerEntry,
};
use WPLokerBJM\Core\Container\Support\WPHooks\Invoker\HookInvoker;
use WPLokerBJM\Shared\Utilities\DataObject\TraitDataObject;
use WPLokerBJM\Shared\Utilities\SharedUtils;

/**
 * @mixin ContainerRegistryHandlerEntry&RuntimeRegistryHandlerEntry
 * @template TShape
 */
trait HandlerEntryTrait
{
    /** @use TraitDataObject<TShape> */
    use TraitDataObject;
    public private(set) null|WeakReference|HookInvoker $handler = null {
        get => $this->handler instanceof WeakReference ? $this->handler->get() : $this->handler = null;
        set => \is_object($value)
            ? ($value instanceof WeakReference
                ? $value
                : WeakReference::create($value)
            )
            : $value;
    }

    /** Cached invoker label in case destroyed */
    public readonly string $invokerLabel;
    public private(set) int $unregistrationFailureCount = 0;
    public private(set) bool $registered = false;
    /** @var ?\Closure(static $entry): void */
    public private(set) ?\Closure $onEntryRemoval = null;
    public private(set) bool $releasedFromPool = false;
    public private(set) bool $isDestroyed = false;
    /** @var \WeakReference<static> */
    public protected(set) \WeakReference $self {
        get => $this->self ??= WeakReference::create($this);
    }

    /**
     * Automatically unregister handler when this entry have 0 reference, useful for @see WPHooksInstanceRegistry.
     */
    public function __destruct()
    {
        $this->isDestroyed = true;
        if (static::$shutdownPhase) return;
        $this->releaseFromPool();
        $cb = $this->handler?->onUnregisterDoCallback ?? null;
        if (is_callable($cb)) $cb();
    }

    public function register(): static
    {
        global $wp_filter;
        $handler = $this->handler;
        if ($this->registered || $handler === null) return $this;
        $this->registered = match ($this->type) {
            'action' => \add_action($this->hook, $handler, $this->priority, $this->acceptedArgs),
            'filter' => \add_filter($this->hook, $handler, $this->priority, $this->acceptedArgs),
        };
        $this->installSentinel($wp_filter[$this->hook]);

        try {
            $handler->initOnUnregisterDoCallback();
        } catch (\Throwable $e) {
            $this->logger->error(__METHOD__, 'Failed to prepare onUnregisterDo for ', [
                'invokerLabel' => $handler->label,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
        $handler->emitLiveDebug(LiveDebugPhase::Registered);
        if (!$this->hasCallbackRegisteredOnWordpress()) $this->releaseFromPool();
        return $this;
    }

    public function unregister(UnregistrationSource $requestedBy = UnregistrationSource::Manual): bool
    {
        $startedAt = \hrtime(true);

        $this->emitUnregistration(LiveUnregistrationPhase::UnregisterRequested, new LiveUnregistrationResultDTO(
            requestedBy: $requestedBy,
            removed: false,
            failureCount: $this->unregistrationFailureCount,
            stillDispatching: $this->stillDispatchingSameHook(),
        ));

        if (!$this->hasCallbackRegisteredOnWordpress()) {
            $this->emitUnregistration(LiveUnregistrationPhase::UnregisterFailed, new LiveUnregistrationResultDTO(
                requestedBy: $requestedBy,
                removed: false,
                failureCount: $this->unregistrationFailureCount,
                stillDispatching: $this->stillDispatchingSameHook(),
                elapsedUs: 0,
                errorMessage: 'callback_not_registered',
            ));
            return false;
        }
        $handler = $this->handler;
        $result = match ($this->type) {
            'action' => remove_action($this->hook, $handler, $this->priority),
            'filter' => remove_filter($this->hook, $handler, $this->priority),
        };

        $elapsedUs = (int) ((\hrtime(true) - $startedAt) / 1000);

        if (!$result) {
            $this->unregistrationFailureCount++;
            $this->emitUnregistration(LiveUnregistrationPhase::UnregisterFailed, new LiveUnregistrationResultDTO(
                requestedBy: $requestedBy,
                removed: false,
                failureCount: $this->unregistrationFailureCount,
                stillDispatching: $this->stillDispatchingSameHook(),
                elapsedUs: $elapsedUs,
                errorMessage: 'remove_callback_returned_false',
            ));
            return $result;
        }

        $this->registered = false;
        if (is_callable($handler?->onUnregisterDoCallback ?? null)) ($handler->onUnregisterDoCallback)();

        $this->emitUnregistration(LiveUnregistrationPhase::Unregistered, new LiveUnregistrationResultDTO(
            requestedBy: $requestedBy,
            removed: true,
            failureCount: $this->unregistrationFailureCount,
            stillDispatching: $this->stillDispatchingSameHook(),
            elapsedUs: (int) ((\hrtime(true) - $startedAt) / 1000),
        ));
        return $result;
    }

    public function stillDispatchingSameHook(): bool
    {
        return match ($this->type) {
            'action' => \doing_action($this->hook),
            'filter' => \doing_filter($this->hook),
            default => false,
        };
    }

    public function isCurrentlyExecuting(): bool
    {
        return ($this->handler?->dispatchDepth ?? 0) >= 1;
    }

    /**
     * WP Core added param priority since 6.9.0, better for O(1) check
     * @return bool
     */
    public function hasCallbackRegisteredOnWordpress(): bool
    {
        $handler = $this->handler;
        if ($handler === null) return $this->registered = false;
        return $this->registered = match ($this->type) {
            'action' => \has_action($this->hook, $handler, $this->priority),
            'filter' => \has_filter($this->hook, $handler, $this->priority),
        };
    }

    /** @param \Closure(static): void $callback */
    public function setOnEntryRemovalCallback(\Closure $callback): void
    {
        $this->onEntryRemoval = $callback;
    }

    public function releaseFromPool(): void
    {
        if ($this->releasedFromPool) return;

        $this->releasedFromPool = true;

        $callback = $this->onEntryRemoval;
        $this->onEntryRemoval = null;

        if ($callback === null) return;

        try {
            $callback($this);
        } catch (\Throwable $e) {
            $this->logger->error(__METHOD__, 'Entry removal callback failed for ' . $this->invokerLabel, [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
    }

    /**
     * Emit one unregistration phase through the invoker that owns the probe.
     */
    private function emitUnregistration(
        LiveUnregistrationPhase $phase,
        ?LiveUnregistrationResultDTO $result = null,
    ): void {
        $handler = $this->handler;
        if ($handler === null) return;

        $handler->emitLiveUnregistrationDebug($phase, $this->registered, $result);
    }

    private function installSentinel(\WP_Hook $wpHook): bool
    {
        $handler = $this->handler;
        if ($handler === null || $this->releasedFromPool || $this->isDestroyed) return false;
        $key = null;
        $callbacks = &$wpHook->callbacks;
        if (!\function_exists('_wp_filter_build_unique_id')) {
            foreach ($callbacks[$this->priority] as $idx => $callback) {
                if ($callback['function'] === $handler) {
                    $key = $idx;
                    break;
                }
            }
        } else {
            $key = \_wp_filter_build_unique_id($this->hook, $handler, $this->priority);
        }

        if (!$key) return false;

        if (!isset($callbacks[$this->priority][$key])) return false;

        $callbacks[$this->priority][$key]['wphooks_entry_sentinel'] ??= $this->createSentinel();
        return true;
    }

    private function createSentinel()
    {
        return new class($this->self, __METHOD__ . '()') {
            /**
             * @param \WeakReference<ContainerRegistryHandlerEntry|RuntimeRegistryHandlerEntry> $weakRef
             */
            public function __construct(public readonly \WeakReference $weakRef, public readonly string $logLocation) {}
            public function __destruct()
            {
                global $wp_filter;
                $entry = $this->weakRef->get();
                if ($entry === null || $entry->releasedFromPool || $entry->isDestroyed || $entry::$shutdownPhase) return;
                $logLocation = $this->logLocation . '::' . __FUNCTION__ . '()';
                if (($wp_filter[$entry->hook] ?? null) instanceof \WP_Hook && $entry->hasCallbackRegisteredOnWordpress()) {
                    $wpHook = $wp_filter[$entry->hook];
                    /**
                     * @param ContainerRegistryHandlerEntry|RuntimeRegistryHandlerEntry $entry
                     */
                    $cb = $this->closureBindEntry(static function (ContainerRegistryHandlerEntry|RuntimeRegistryHandlerEntry $entry, \WP_Hook $wpHook, string $logLocation) {
                        (void) $entry->installSentinel($wpHook);
                        SharedUtils::isDevelopment() && $entry->logger->debug($logLocation, 'Registry its entry sentinel re-installed for: ' . $entry->invokerLabel, [
                            'invokerLabel' => $entry->invokerLabel,
                            'registered' => $entry->registered,
                            'releasedFromPool' => $entry->releasedFromPool,
                            'isDestroyed' => $entry->isDestroyed,
                            'invokerStillAlive' => $entry->handler ? true : false,
                            'currentHookTimeline' => \current_filter()
                        ]);
                    });
                    // plugin may copy array without sentinel, so we need to install it again
                    $cb($entry, $wpHook, $logLocation);
                    return;
                };
                $entry->releaseFromPool();
                SharedUtils::isDevelopment() && $entry->logger->debug($logLocation, 'Released entry from pool for: ' . $entry->invokerLabel, [
                    'invokerLabel' => $entry->invokerLabel,
                    'registered' => $entry->registered,
                    'releasedFromPool' => $entry->releasedFromPool,
                    'isDestroyed' => $entry->isDestroyed,
                    'invokerStillAlive' => $entry->handler ? true : false,
                    'currentHookTimeline' => \current_filter()
                ]);
            }

            /**
             * @template T
             * @param T $callback 
             * @return T
             * @param-closure-this ContainerRegistryHandlerEntry|RuntimeRegistryHandlerEntry $callback 
             */
            private function closureBindEntry(\Closure $callback): ?\Closure
            {
                $entry = $this->weakRef->get();
                if (!$entry) return null;
                return \Closure::bind($callback, null, $entry);
            }
        };
    }
}
