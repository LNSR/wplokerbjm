<?php

namespace WPLokerBJM\Core\Container;

use WPLokerBJM\Core\Container\Attributes\Action;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\{WPHooksContainerRegistry, WPHooksInstanceRegistry};
use WPLokerBJM\Shared\Log\Logger;
use WPLokerBJM\Shared\Utilities\SharedUtils;

/**
 * Initializes core services in the wplokerbjm theme by registering WordPress hooks.
 *
 * Delegates to WPHooksContainerRegistry which stores hooks as identifiable
 * HookInvoker instances, enabling unregistration by class/method.
 *
 * Each hook defers container resolution to the moment WordPress fires it.
 * The underlying service is NOT instantiated during `initialize()` —
 * only when the hook runs. Combined with `->lazy()` autowire definitions,
 * a service is constructed at most once per request.
 *
 * ## Usage
 * Call `initialize()` to register all discovered hooks with WordPress.
 * @see WPLokerBJM\WPLokerBJMBootstrap from MU-Plugin
 * @see \WPLokerBJM\Core\Container\Definitions\Core
 */
class Init
{
    private bool $initialized = false;

    public function __construct(
        private readonly WPHooksContainerRegistry $containerRegistry,
        private readonly WPHooksInstanceRegistry $instanceRegistry
    ) {}

    public function __destruct()
    {
        !defined('WPLOKERBJM_TEST_ENV') && $this->shutdown();
    }

    #[Action('shutdown', \PHP_INT_MAX, once: true)]
    private function shutdown(): void
    {
        SharedUtils::doActivityAtEndRequest(Logger::flush(...));
    }

    #[Action('muplugins_loaded', PHP_INT_MAX, 0, once: true)]
    #[Action('plugins_loaded', PHP_INT_MAX, 0, once: true)]
    #[Action('setup_theme', PHP_INT_MAX, 0, once: true)]
    #[Action('after_setup_theme', PHP_INT_MAX, 0, once: true)]
    #[Action('init', PHP_INT_MAX, 0, once: true)]
    #[Action('wp_loaded', PHP_INT_MAX, 0, once: true)]
    #[Action('parse_request', PHP_INT_MAX, 0, once: true)]
    #[Action('rest_api_init', PHP_INT_MAX, 0, once: true)]
    #[Action('admin_init', PHP_INT_MAX, 0, once: true)]
    #[Action('template_redirect', PHP_INT_MAX, 0, once: true)]
    #[Action('wp', PHP_INT_MAX, 0, once: true)]
    #[Action('wp_abilities_api_init', PHP_INT_MAX, 0, once: true)]
    #[Action('wp_footer', PHP_INT_MAX, 0, once: true)]
    #[Action('wp_head', PHP_INT_MAX, 0, once: true)]
    #[Action('wp_enqueue_scripts', PHP_INT_MAX, 0, once: true)]
    #[Action('send_headers', PHP_INT_MAX, 0, once: true)]
    public function reconcileRegistries(): void
    {
        $this->containerRegistry->reconcileBookkeeping(false);
        $this->instanceRegistry->reconcileBookkeeping(false);
    }

    /**
     * Register all WordPress hooks from attributes via the registry.
     *
     * @return void
     */
    public function initialize(): void
    {
        if ($this->initialized) {
            return; // prevent double registration of hooks
        }

        $this->containerRegistry->initialize();
        $this->initialized = true;
    }
}
