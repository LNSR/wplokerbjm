<?php

namespace WPLokerBJM\Core\Wordpress\Plugins\ThirdParty\WPGraphQL;

use GraphQL\Executor\ExecutionResult;
use WPLokerBJM\Core\Container\Support\InstanceDiscovery\Abstract\AsInnerClass;
use WPLokerBJM\Core\Container\Support\WPHooks\Abstract\ModuleHookMetadata;
use WPLokerBJM\Core\Wordpress\Plugins\PluginConfigInterface;
use WPLokerBJM\Shared\Log\Logger;
use WPLokerBJM\Core\Container\Attributes\{Action, Filter, Inject};
use WPLokerBJM\Core\Wordpress\Plugins\PluginList;
use WPLokerBJM\Shared\Utilities\{SharedUtils};
use WP_User;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\WPHooksContainerRegistry;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\WPHooksInstanceRegistry;
use WPLokerBJM\Core\Wordpress\Plugins\ThirdParty\Integrations\LiteSpeedGraphQLIntegration;
use WPLokerBJM\Core\Wordpress\Plugins\ThirdParty\Integrations\LitespeedIntegrationCommands;
use WPLokerBJM\Core\Wordpress\Plugins\ThirdParty\WPRestJWTHooks;
use WPLokerBJM\Core\Wordpress\Utilities\WPCookieUtils;
use WPLokerBJM\Services\Auth\JWT\JWTService;
use WPLokerBJM\Services\GraphQL\ETag\WPGraphQLETag;
use WPLokerBJM\Transport\GraphQL\Registration\GraphQLRegistration;

/**
 * WPGraphQL-related hooks extracted from GlobalHooks.
 * @phpstan-import-type GraphQLDataType from GraphQLRegistration
 */
final class WPGraphQL implements PluginConfigInterface
{
    public static function isActive(): bool
    {
        return PluginList::WpGraphql->isActive();
    }

    #[Action('graphql_init', once: true)]
    protected function boot(): void
    {
        do_action(WPHooksContainerRegistry::ACTIVATE_DEFERRED_BY_TAGS, ['graphql']);

        $modules = [
            $this->graphQlPluginSettings,
            $this->bootGraphqlRequest,
        ];

        foreach ($modules as $module) {
            do_action(WPHooksInstanceRegistry::REGISTER_HOOKS, $module);
        }
    }
    
    #region GraphQlPluginSettings
    /**
     * @phpstan-ignore-next-line
     * @var class@anonymous::class
     */
    protected private(set) ?ModuleHookMetadata $graphQlPluginSettings = null {
        get {
            return $this->graphQlPluginSettings ??= new class(__CLASS__, __PROPERTY__) extends ModuleHookMetadata {
                
                #[Filter('graphql_get_setting_section_field_value', 11, 3, executeIf: static function (string $option_name, ?self $self) {
                    return $self?->targetedOptionNames($option_name) ?? false;
                })]
                /**
                 * @see get_graphql_setting
                 * @see \WPGraphQL\Admin\Settings\Settings::register_settings() => {
                 *  public_introspection_enabled,
                 *  debug_mode_enabled,
                 * }
                 * @see \WPGraphQL\SmartCache\Admin\Settings::init()
                 * @param 'public_introspection_enabled'|'debug_mode_enabled' $option_name
                 */
                public function setSettings(mixed $value, mixed $default_value, string $option_name): mixed
                {
                    return match ($this->targetedOptionNames($option_name)) {
                        true => SharedUtils::isDevelopment() ? 'on' : 'off',
                        false => $value,
                    };
                }

                private function targetedOptionNames(string $option_name): bool
                {
                    return match ($option_name) {
                        'public_introspection_enabled', 'debug_mode_enabled' => true,
                        default => false,
                    };
                }
            };
        }
    }
    
    #endregion

    #region GraphQL Boot

    /**
     * @phpstan-ignore-next-line
     * @var class@anonymous::class
     */
    protected private(set) ?AsInnerClass $bootGraphqlRequest = null {
        get {
            return $this->bootGraphqlRequest ??= new class(__CLASS__, __PROPERTY__) extends AsInnerClass {
                #[Inject]
                private LiteSpeedGraphQLIntegration $liteSpeedIntegration;
                #[Inject]
                private WPCookieUtils $cookieUtils;

                #[Inject([WPGraphQLETag::class, 'checkEarly304AndExit'], lazy: true)]
                private \Closure $checkEarly304AndExit;

                #[Inject([JWTService::class, 'injectJwtFromCookie'], lazy: true)]
                private \Closure $injectJwtFromCookie;

                /**
                 * Unified init request handler: checks ETag cache before performing auth.
                 */
                #[Action('init_graphql_request', 0, once: true)]
                public function handleInitRequest(): void
                {
                    $this->liteSpeedIntegration->liteSpeedCommands?->setCacheable();
                    $this->authenticateViaCookie();
                    ($this->checkEarly304AndExit)();
                }

                /**
                 * Authenticate GraphQL requests
                 * Must be logged in Wordpress to have the cookies, but this allows GraphQL requests to be authenticated for decoupled frontend.
                 */
                private function authenticateViaCookie(): void
                {
                    $cookie = $this->cookieUtils->WordpressAuthCookieInfo;
                    if (empty($cookie->name)) return;

                    ($this->injectJwtFromCookie)();

                    $scheme = str_starts_with($cookie->name, 'wordpress_sec_') ? 'secure_auth' : 'logged_in';
                    $user_id = \wp_validate_auth_cookie($cookie->value, $scheme);
                    if ($user_id === false) return;

                    \wp_set_current_user((int) $user_id);
                    \wp_get_current_user();
                }
            };
        }
    }

    #endregion
}
