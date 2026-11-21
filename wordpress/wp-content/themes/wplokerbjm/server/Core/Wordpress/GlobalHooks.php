<?php

namespace WPLokerBJM\Core\Wordpress;

use RankMath\Frontend\Head;
use WPLokerBJM\Core\Wordpress\Plugins\ThirdParty\Rankmath;
use WPLokerBJM\Shared\Utilities\SharedUtils;
use WPLokerBJM\Models\Schema\PostTypes;
use WPLokerBJM\Shared\Log\Logger;
use WPLokerBJM\Core\Container\Attributes\{Action, Filter};
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\WPHooksContainerRegistry;
use WPLokerBJM\WPLokerBJMBootstrap;

/*======================================================================
 | Temporary Global Hooks Classes Purgatory
 ======================================================================*/

/*======================================================================
 | LANGUAGE HOOKS
 ======================================================================*/

/**
 * Force locale to Indonesian on the frontend for consistent user experience,
 * while keeping admin in English.
 */
class LanguageHooks
{
    #[Filter(
        'locale',
        30,
        once: true,
        registerIf: static function (): bool {
            return !is_admin() && !SharedUtils::isWPCLI();
        },
        executeIf: static function (string $locale): bool {
            return $locale !== 'id_ID';
        },
        onUnregisterDo: static function (): void {
            \remove_all_filters('locale');
        },
    )]
    public function frontendLocalHTMLl10n(string $locale = 'id_ID'): string
    {
        return $locale = 'id_ID';
    }
}

/*======================================================================
 | HTTP HOOKS
 ======================================================================*/
class HTTPHooks
{
    #[Action(
        'mu_plugin_loaded',
        PHP_INT_MIN,
        registerIf: static function (): bool {
            return !SharedUtils::isDevelopment() && !SharedUtils::isWPCLI();
        },
        executeIf: static function (WPLokerBJMBootstrap $bootstrap, string $pluginPath, WPHooksContainerRegistry $registry): bool {
            $result = $pluginPath === $bootstrap->nameMUpluginFile;
            try {
                return $result;
            } finally {
                if ($result) $registry->unregisterByCallable([__CLASS__, 'setRemoteAddr']);
            }
        }
    )]
    //** forwarded IP from the SvelteKit frontend
    public function setRemoteAddr(string $pluginPath): void
    {
        if (isset($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_CF_CONNECTING_IP'];
            return;
        }

        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_X_FORWARDED_FOR'];
        }
    }
}
