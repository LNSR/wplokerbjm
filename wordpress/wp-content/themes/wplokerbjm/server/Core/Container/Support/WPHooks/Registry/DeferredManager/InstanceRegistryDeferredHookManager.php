<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager;

use ActivateRuntimeEntry;
use WPLokerBJM\Core\Container\Support\WPHooks\Registrations\InstanceHookMetadata;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\{
    WPHooksInstanceRegistry,
};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Handlers\DeferredHookEntryHandler;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\DeferredManager\Scheduler\DeferredScheduler;
use WPLokerBJM\Core\Container\Support\WPHooks\Debug\DeferredActivationSource;
use WPLokerBJM\Core\Container\Support\WPHooks\Provider\WPHookPlanProvider;
use WPLokerBJM\Core\Container\Support\WPHooks\Logger\{HookLoggerInterface, NullHookLogger};
use WPLokerBJM\Core\Container\Support\WPHooks\Trait\DeferredHooksTrait;
use WPLokerBJM\Core\Container\Support\WPHooks\Utilities\{HookPattern, HookTagUtilities};
use WPLokerBJM\Shared\Utilities\SharedUtils;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\Resolver\InstanceRegistryRuntimeHookResolver;

/**
 * @phpstan-import-type ActivateRuntimeEntry from WPHooksInstanceRegistry
 */
class InstanceRegistryDeferredHookManager
{
    use DeferredHooksTrait;

    /** @var \WeakMap<object, array<string, DeferredHookEntryHandler>> */
    protected \WeakMap $deferredHandlers;

    public function __construct(
        private WPHookPlanProvider $provider,
        private InstanceRegistryRuntimeHookResolver $runtimeResolver = new InstanceRegistryRuntimeHookResolver(),
        private readonly HookLoggerInterface $logger = new NullHookLogger(),
    ) {
        $this->deferredHandlers = new \WeakMap();
        $this->schedulerEntries = new \WeakMap();
        $this->activationInProgress = new \WeakMap();
        $this->unregistrationInProgress = new \WeakMap();
    }

    /**
     * Remove deferred entries for one callable target of a live instance.
     *
     * Mirrors {@see WPHooksInstanceRegistry::unregisterByCallableInLiveInstance()}:
     * deferred entries are not in the active pool yet, so without this they
     * would resurrect the hook when their trigger fires.
     */
    public function unregisterInstanceCallableDeferredEntries(object $instance, string $targetName): int
    {
        $entries = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if (!$this->runtimeResolver->matchesCallableTarget($entry->key, $targetName)) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $entries[] = $entry;
        }

        $unregistered = $this->unregisterMatchingDeferredEntries(
            $entries,
            $instance,
        );
        unset($entries);
        return $unregistered;
    }

    public function releaseAllBookkeeping(): void
    {
        if ($this->deferredHandlers->count() === 0) return;
        foreach ($this->deferredHandlers as $owner => $entries) {
            foreach ($entries as $key => $entry) {
                $entry->releaseFromPool();
            }
        }

        $this->deferredHandlers = new \WeakMap();
        $this->schedulerEntries = new \WeakMap();
    }

    /**
     * Activate deferred entries for one callable target of a live instance.
     *
     * Mirrors {@see WPHooksInstanceRegistry::activateDeferredByCallableInLiveInstance()}:
     * entries are re-gated through {@see gateDeferredActivation()} immediately
     * before activation, so a `registerIf` that still rejects keeps them
     * parked for a later attempt.
     *
     * @param ActivateRuntimeEntry $activateEntry
     * @return int Number of newly activated entries.
     */
    public function activateInstanceCallableDeferredEntries(object $instance, string $targetName, callable $activateEntry): int
    {
        $keys = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if (!$this->runtimeResolver->matchesCallableTarget($entry->key, $targetName)) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $keys[$key] = true;
        }
        unset($entry);
        return $this->activateMatchingDeferredEntries(
            \array_keys($keys),
            $activateEntry,
            DeferredActivationSource::Manual,
            $instance,
        );
    }

    /**
     * Activate every deferred entry owned by one live instance (all members).
     *
     * "Class-scoped" on the runtime path means the registration site of the
     * given live object: runtime ownership is per instance, so sibling
     * instances of the same class stay untouched. Entries are re-gated through
     * {@see gateDeferredActivation()} immediately before activation; a
     * rejecting `registerIf` keeps them parked.
     *
     * @param ActivateRuntimeEntry $activateEntry
     * @return int Number of newly activated entries.
     */
    public function activateInstanceClassDeferredEntries(object $instance, callable $activateEntry): int
    {
        return $this->activateMatchingDeferredEntries(
            \array_keys($this->ownedEntries($instance)),
            $activateEntry,
            DeferredActivationSource::Manual,
            $instance,
        );
    }

    /**
     * Remove every deferred entry owned by one live instance (all members).
     *
     * Counterpart of {@see activateInstanceClassDeferredEntries()}: the whole
     * deferred scope of the instance is dropped, while already-active
     * registrations are untouched.
     *
     * @return int Number of removed deferred entries.
     */
    public function unregisterInstanceClassDeferredEntries(object $instance): int
    {
        $entries = [];
        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $entries[] = $entry;
        }
        unset($entry);
        $unregistered = $this->unregisterMatchingDeferredEntries(
            $entries,
            $instance,
        );
        unset($entries, $instance);
        return $unregistered;
    }

    /**
     * Activate deferred entries owned by one live instance for a specific
     * WordPress hook name.
     *
     * The owner bucket keeps sibling instances deferred even when they expose
     * the same hook. Entries are re-gated through
     * {@see gateDeferredActivation()} immediately before activation.
     *
     * @param ActivateRuntimeEntry $activateEntry
     * @return int Number of newly activated entries.
     */
    public function activateInstanceHookDeferredEntries(object $instance, string $hook, callable $activateEntry): int
    {
        $keys = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if ($entry->hook !== $hook) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $keys[$key] = true;
        }
        unset($entry);
        return $this->activateMatchingDeferredEntries(
            \array_keys($keys),
            $activateEntry,
            DeferredActivationSource::Manual,
            $instance,
        );
    }

    /**
     * Remove deferred entries owned by one live instance for a specific
     * WordPress hook name.
     *
     * Only touches the deferred pool — active registrations are kept.
     *
     * @return int Number of removed deferred entries.
     */
    public function unregisterInstanceHookDeferredEntries(object $instance, string $hook): int
    {
        $entries = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if ($entry->hook !== $hook) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $entries[] = $entry;
        }
        unset($entry);
        $unregistered = $this->unregisterMatchingDeferredEntries(
            $entries,
            $instance,
        );
        unset($entries);
        return $unregistered;
    }

    /**
     * Activate deferred entries owned by one live instance whose hook name
     * matches a wildcard pattern.
     *
     * @param ActivateRuntimeEntry $activateEntry
     * @return int Number of newly activated entries.
     */
    public function activateInstanceHookPatternDeferredEntries(object $instance, string $pattern, callable $activateEntry): int
    {
        HookPattern::assertValid($pattern);
        $keys = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if (!HookPattern::matches($entry->hook, $pattern)) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $keys[$key] = true;
        }
        unset($entry);
        return $this->activateMatchingDeferredEntries(
            \array_keys($keys),
            $activateEntry,
            DeferredActivationSource::Manual,
            $instance,
        );
    }

    /**
     * Remove deferred entries owned by one live instance whose hook name
     * matches a wildcard pattern.
     *
     * @return int Number of removed deferred entries.
     */
    public function unregisterInstanceHookPatternDeferredEntries(object $instance, string $pattern): int
    {
        HookPattern::assertValid($pattern);
        $entries = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if (!HookPattern::matches($entry->hook, $pattern)) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $entries[] = $entry;
        }
        unset($entry);
        $unregistered = $this->unregisterMatchingDeferredEntries(
            $entries,
            $instance,
        );
        unset($entries);
        return $unregistered;
    }

    /**
     * Activate deferred entries owned by one live instance carrying at least
     * one of the supplied tags.
     *
     * @param array<int, string|\BackedEnum> $tags Tag list; matching is OR.
     * @param ActivateRuntimeEntry $activateEntry
     * @return int Number of newly activated entries.
     */
    public function activateInstanceTagsDeferredEntries(object $instance, array $tags, callable $activateEntry): int
    {
        $tags = HookTagUtilities::normalizeTags($tags);
        if ($tags === []) return 0;

        $keys = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if (\array_intersect($tags, (array) ($entry->tags ?? [])) === []) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $keys[$key] = true;
        }
        unset($entry);
        return $this->activateMatchingDeferredEntries(
            \array_keys($keys),
            $activateEntry,
            DeferredActivationSource::Manual,
            $instance,
        );
    }

    /**
     * Remove deferred entries owned by one live instance carrying at least
     * one of the supplied tags.
     *
     * @param array<int, string|\BackedEnum> $tags Tag list; matching is OR.
     * @return int Number of removed deferred entries.
     */
    public function unregisterInstanceTagsDeferredEntries(object $instance, array $tags): int
    {
        $tags = HookTagUtilities::normalizeTags($tags);
        if ($tags === []) return 0;

        $entries = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if (\array_intersect($tags, (array) ($entry->tags ?? [])) === []) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $entries[] = $entry;
        }
        unset($entry);
        $unregistered = $this->unregisterMatchingDeferredEntries(
            $entries,
            $instance,
        );
        unset($entries);
        return $unregistered;
    }

    /**
     * Activate deferred entries owned by one live instance carrying at least
     * one tag matching any supplied wildcard pattern.
     *
     * @param array<int, string> $patterns Tag wildcard patterns.
     * @param ActivateRuntimeEntry $activateEntry
     * @return int Number of newly activated entries.
     */
    public function activateInstanceTagPatternDeferredEntries(object $instance, array $patterns, callable $activateEntry): int
    {
        if ($patterns === []) return 0;
        HookPattern::assertValidAll($patterns);

        $keys = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if (!HookPattern::matchesAny((array) ($entry->tags ?? []), $patterns)) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $keys[] = $key;
        }
        unset($entry);
        return $this->activateMatchingDeferredEntries(
            $keys,
            $activateEntry,
            DeferredActivationSource::Manual,
            $instance,
        );
    }

    /**
     * Remove deferred entries owned by one live instance carrying at least
     * one tag matching any supplied wildcard pattern.
     *
     * @param array<int, string> $patterns Tag wildcard patterns.
     * @return int Number of removed deferred entries.
     */
    public function unregisterInstanceTagPatternDeferredEntries(object $instance, array $patterns): int
    {
        if ($patterns === []) return 0;
        HookPattern::assertValidAll($patterns);

        $entries = [];

        foreach ($this->ownedEntries($instance) as $key => $entry) {
            if (!HookPattern::matchesAny((array) ($entry->tags ?? []), $patterns)) continue;
            if ($entry->releasedFromPool || ($this->activationInProgress[$entry] ?? 0) > 0 || ($this->unregistrationInProgress[$entry] ?? 0) > 0) {
                continue;
            }
            $entries[] = $entry;
        }
        unset($entry);
        $unregistered = $this->unregisterMatchingDeferredEntries(
            $entries,
            $instance,
        );
        unset($entries);
        return $unregistered;
    }

    /**
     * Register a deferRegisterUntilHook entry on the runtime path: the handler
     * is held in the owner's deferred bucket until the trigger hook fires, then
     * activated automatically. The trigger listener is a filter callback, so
     * apply_filters() keeps its value during activation.
     *
     * @param string|\Closure|null $deferRegisterUntilHook Trigger hook name or closure resolving to one.
     * @param ActivateRuntimeEntry $activateEntry
     */
    public function deferManualUntilHook(
        string|\Closure|null $deferRegisterUntilHook,
        DeferredHookEntryHandler $entry,
        InstanceHookMetadata $entryMeta,
        callable $activateEntry
    ): void {
        $owner = $entry->instance?->get();
        if ($owner === null) return;

        $triggerHook = $deferRegisterUntilHook ?? $entryMeta->deferRegisterUntilHook;
        if ($triggerHook instanceof \Closure) {
            $triggerHook = $this->provider->resolveHookName(
                $triggerHook,
                $entryMeta->deferRegisterUntilHookParams,
                $entry->handler->label,
                $owner,
            );
        }

        $this->addDeferred($entry);

        $deferredKey = $entry->toUniqueKey();

        if (did_action($triggerHook) >= 1 || did_filter($triggerHook) >= 1) {
            $this->activateMatchingDeferredEntries(
                [$deferredKey],
                $activateEntry,
                DeferredActivationSource::SchedulerImmediate,
                $owner,
            );
            return;
        }

        $entryRef = $entry->self;
        $scheduler = new DeferredScheduler(
            logger: $this->logger,
            triggerHook: $triggerHook,
            entry: $entryRef,
            activationCommand: $this->activationCommand,
            activateEntry: $activateEntry,
        );

        $entry->setScheduler($scheduler->self);

        $this->schedulerEntries[$scheduler] = $entryRef;
    }

    /**
     * Hold a deferred entry for manual activation.
     *
     * With a trigger this delegates to {@see deferManualUntilHook()}; without
     * one the entry simply sits in the owner's pool until
     * {@see WPHooksInstanceRegistry::activateDeferredByCallableInLiveInstance()}
     * (or another deferred activation API) picks it up.
     *
     * @param ActivateRuntimeEntry $activateEntry
     */
    public function deferManualRegistration(
        DeferredHookEntryHandler $entry,
        string|\Closure|null $deferRegisterUntilHook,
        InstanceHookMetadata $entryMeta,
        callable $activateEntry
    ): void {
        if ($deferRegisterUntilHook === null) {
            $this->addDeferred($entry);
            return;
        }

        $this->deferManualUntilHook($deferRegisterUntilHook, $entry, $entryMeta, $activateEntry);
    }

    protected function deferredGet(string $key, ?object $owner = null): ?DeferredHookEntryHandler
    {
        if ($owner === null || !isset($this->deferredHandlers[$owner])) return null;

        return $this->deferredHandlers[$owner][$key] ?? null;
    }

    protected function deferredPut(string $key, DeferredHookEntryHandler $entry, ?object $owner = null): void
    {
        if ($owner === null) return;

        $bucket = isset($this->deferredHandlers[$owner]) ? $this->deferredHandlers[$owner] : [];
        $entry->setOnEntryRemovalCallback($this->entryRemovalCommand);
        $bucket[$key] = $entry;
        $this->deferredHandlers[$owner] = $bucket;
    }

    protected function deferredRemove(string $key, ?object $owner = null): void
    {
        if ($owner === null || !isset($this->deferredHandlers[$owner])) return;

        $bucket = $this->deferredHandlers[$owner];
        $entry = $bucket[$key] ?? null;
        if ($entry !== null && !$entry->releasedFromPool) {
            $entry->releaseFromPool();
        }
        unset($bucket[$key]);

        if ($bucket === []) {
            unset($this->deferredHandlers[$owner]);
            return;
        }

        $this->deferredHandlers[$owner] = $bucket;
    }

    protected function deferredCount(?object $owner = null): int
    {
        if ($owner === null || !isset($this->deferredHandlers[$owner])) return 0;

        return \count($this->deferredHandlers[$owner]);
    }

    protected function deferredEntries(?object $owner = null): array
    {
        if ($owner === null || !isset($this->deferredHandlers[$owner])) return [];

        return $this->deferredHandlers[$owner];
    }

    /** @var \Closure(DeferredHookEntryHandler $entry): void */
    protected ?\Closure $entryRemovalCommand = null {
        get {
            if ($this->entryRemovalCommand !== null) return $this->entryRemovalCommand;
            $logger = $this->logger;
            $self = $this->self;
            return $this->entryRemovalCommand = static function (DeferredHookEntryHandler $entry) use ($logger, $self): void {
                SharedUtils::isDevelopment() && $logger->debug(DeferredScheduler::class, 'Removing deferred entry scheduler from: ' . $entry->handler->label);
                $manager = $self->get();
                if ($manager === null || $entry->instance->get() === null) return;
                $manager->deferredRemove($entry->toUniqueKey(), $entry->instance->get());
                $manager->checkSchedulers();
            };
        }
    }

    /**
     * Re-evaluate the registerIf registration gate when activating a deferred
     * runtime entry. A dead owner can never activate.
     */
    private function gateDeferredActivation(DeferredHookEntryHandler $data): bool
    {
        $owner = $data->instance?->get();
        if ($owner === null) return false;

        $registerIf = $data->registerIf ?? null;
        if ($registerIf === null) {
            return true;
        }

        try {
            $allowed = $this->provider->evaluateRegistrationGate(
                $registerIf,
                $data->registerIfParams ?? [],
                $data->handler->label,
                $owner,
            );
        } catch (\Throwable $e) {
            $this->logger->warning(__METHOD__, 'Skipping deferred hook activation ' . $data->handler->label . ' — registerIf gate threw: ' . $e->getMessage());
            return false;
        }

        if (!$allowed) {
            SharedUtils::isDevelopment() && $this->logger->info(__METHOD__, 'Skipping deferred hook activation ' . $data->handler->label . ' — registerIf gate returned false.');
            return false;
        }

        return true;
    }

    /**
     * Return the owner's live bucket, pruning entries whose owner reference
     * no longer points at this instance.
     *
     * @return array<string, DeferredHookEntryHandler>
     */
    private function ownedEntries(object $instance): array
    {
        $entries = $this->deferredEntries($instance);

        foreach ($entries as $key => $entry) {
            if ($entry->instance?->get() === $instance) continue;
            $this->deferredRemove($key, $instance);
            unset($entries[$key]);
        }

        return $entries;
    }
}
