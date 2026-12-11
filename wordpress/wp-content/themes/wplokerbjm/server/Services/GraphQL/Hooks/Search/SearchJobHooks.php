<?php

namespace WPLokerBJM\Services\GraphQL\Hooks\Search;

use DI\Attribute\Injectable;
use GraphQL\Server\OperationParams;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ResolveInfo;
use WPGraphQL\AppContext;
use WPLokerBJM\Core\Container\Support\WPHooks\Abstract\ModuleHookMetadata;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\WPHooksInstanceRegistry;
use WPLokerBJM\Models\Schema\PostTypes;
use WPLokerBJM\Transport\GraphQL\Resolvers\Job\JobsDataResolver;
use WPLokerBJM\Core\Container\Attributes\{Action, Filter};
use WPLokerBJM\QueryBuilders\JobQuery;
use WPLokerBJM\Services\GraphQL\GraphQLRegistration;
use WPGraphQL\Utils\InstrumentSchema;
use WPGraphQL\Utils\Tracing;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\WPHooksContainerRegistry;
use WPLokerBJM\Shared\Log\Logger;
use WPLokerBJM\Transport\GraphQL\Registration\Job\JobRegistrationTypes;
use WPGraphQL\Request;

/*======================================================================
 | SEARCH
 ======================================================================*/

/**
 * Customizes the SQL WHERE clause for WordPress search queries on job posts.
 *
 * This filter intercepts the default WordPress search behavior and replaces it with
 * custom SQL that searches across multiple fields relevant to job listings:
 * - Post titles
 * - Company names (stored in post meta)
 * - Taxonomy terms (e.g., job categories, locations)
 *
 * This enables more comprehensive search results for the job platform, allowing users
 * to find jobs by company name or category even if those terms aren't in the title.
 *
 * Used by: DynamicSearch Graphql endpoint, and any WP_Query with 's' parameter
 * on 'lowongan' post type.
 * Triggered indirectly by:
 * @see JobsDataResolver::resolveSearchJobs
 */
final class SearchJobHooks
{
    private ?\wpdb $wpdb = null {
        get => $this->wpdb ??= $GLOBALS['wpdb'];
        set => $value instanceof \wpdb ? $value : $GLOBALS['wpdb'];
    }

    /**
     * @param \wpdb|null $wpdb
     */
    public function __construct(?\wpdb $wpdb = null)
    {
        $this->wpdb = $wpdb;
    }

    #[Action('graphql_before_execute', 10, 1, once: true, deferRegister: true, tag: ['graphql'])]
    /** @var class@anonymous::class */
    protected ?ModuleHookMetadata $filterPostsSearch = null {
        get {
            return $this->filterPostsSearch ??= new class(__CLASS__, __PROPERTY__, $this->wpdb, $this->filterPostsSearch) extends ModuleHookMetadata {
                public protected(set) bool $batchQuery = false;
                public function __construct(
                    string $outerClass,
                    string $identifier,
                    private ?\wpdb &$wpdb,
                    private ?self &$selfOuterRef
                ) {
                    parent::__construct($outerClass, $identifier);
                }

                /**
                 * @param Request $request currently unused
                 */
                public function __invoke(Request $request): void
                {
                    \do_action(WPHooksInstanceRegistry::REGISTER_HOOKS, $this);
                }

                #[Filter('graphql_is_batch_queries_enabled', 10, 1)]
                public function isBatchQueryEnabled(bool $enabled = false): bool
                {
                    return $this->batchQuery = $enabled;
                }

                /**
                 * @see InstrumentSchema::wrap_fields
                 * @see Tracing::init
                 * !No multi field on 1 query GraphQL so one time check is enough for non batch mode.
                 */
                #[Action('graphql_before_resolve_field', 10, 4, executeIf: static function (ResolveInfo $info, ?self $self, WPHooksInstanceRegistry $registry): bool {
                    if ($self === null) return false;
                    $result = $info->fieldName === JobRegistrationTypes::TYPE_SEARCH_JOBS;
                    if (!$self->batchQuery && !$result) {
                        // batch query disabled and gate failed once immediately teardown module
                        $self->selfOuterRef = null;
                    } elseif ($self->batchQuery && $result) {
                        // passing gate unregister hook so hook will not invoke this gate again.
                        $registry->unregisterByCallableInLiveInstance([$self, 'bootFilterSearch']);
                    }
                    return $result;
                })]
                public function bootFilterSearch(
                    mixed $source,
                    array $args,
                    AppContext $context,
                    ResolveInfo $info,
                ) {
                    \do_action(WPHooksInstanceRegistry::ACTIVATE_DEFERRED_BY_CALLABLE_IN_LIVE_INSTANCE, [$this, 'executeSearchFormSearch']);
                }

                /**
                 * Should match execution stack during @see JobsDataResolver::resolveSearchJobs
                 * @see JobQuery::searchJobsArgs() its query 's' filled by query 'cari'
                 * @param string        $search   The current search SQL fragment (may be empty).
                 * @param \WP_Query     $wp_query The WP_Query object being executed.
                 * @return string Modified search SQL fragment.
                 */
                #[Filter(
                    'posts_search',
                    11,
                    2,
                    deferRegister: true,
                    once: true,
                    executeIf: static function (\WP_Query $wp_query): bool {
                        return $wp_query->is_search() && isset($wp_query->query_vars['s']) && $wp_query->get('post_type') === PostTypes::POST_TYPE_LOWONGAN;
                    },
                    onUnregisterDo: static function (?self $self) {
                        if ($self === null) return;
                        $self->selfOuterRef = null; // end this module lifecycle
                    }
                )]
                public function executeSearchFormSearch(string $search, \WP_Query $wp_query): string
                {
                    return JobQuery::buildPostsSearchSql(
                        $this->wpdb,
                        (string) $wp_query->query_vars['s']
                    );
                }
            };
        }
    }
}
