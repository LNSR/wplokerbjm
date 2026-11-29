<?php

namespace WPLokerBJM\Services\GraphQL\Hooks\Search;

use DI\Attribute\Injectable;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ResolveInfo;
use WPGraphQL\AppContext;
use WPLokerBJM\Transport\GraphQL\Resolvers\Job\JobsDataResolver;
use WPLokerBJM\Core\Container\Attributes\{Action, Filter};
use WPLokerBJM\QueryBuilders\JobQuery;
use WPLokerBJM\Services\GraphQL\GraphQLRegistration;
use WPGraphQL\Utils\InstrumentSchema;
use WPGraphQL\Utils\Tracing;
use WPLokerBJM\Core\Container\Support\WPHooks\Registry\WPHooksContainerRegistry;
use WPLokerBJM\Shared\Log\Logger;
use WPLokerBJM\Transport\GraphQL\Registration\Job\JobRegistrationTypes;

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
    /**
     * @param \wpdb|null $wpdb
     */
    public function __construct(private ?\wpdb $wpdb = null)
    {
        $this->wpdb ??= $GLOBALS['wpdb'];
    }

    /**
     * @see InstrumentSchema::wrap_fields
     * @see Tracing::init
     * Should match execution stack during @see JobsDataResolver::resolveSearchJobs
     */
    #[Action('graphql_before_resolve_field', 10, 4, tag: ['graphql'], deferRegister: true, executeIf: static function (ResolveInfo $info) {
        return $info->fieldName === JobRegistrationTypes::TYPE_SEARCH_JOBS;
    })]
    protected function boot(
        mixed $source,
        array $args,
        AppContext $context,
        ResolveInfo $info,
    ) {
        \do_action(WPHooksContainerRegistry::UNREGISTER_BY_CALLABLE, [$this, __FUNCTION__]);
        \do_action(WPHooksContainerRegistry::ACTIVATE_DEFERRED_BY_CLASS, $this);
    }

    /**
     * @see JobQuery::searchJobsArgs() its query 's' filled by query 'cari'
     * @param string        $search   The current search SQL fragment (may be empty).
     * @param \WP_Query     $wp_query The WP_Query object being executed.
     * @return string Modified search SQL fragment.
     */
    #[Filter('posts_search', 11, 2, deferRegister: true, once: true)]
    public function filterPostsSearch(string $search, \WP_Query $wp_query): string
    {
        return JobQuery::buildPostsSearchSql(
            $this->wpdb,
            (string) ($wp_query->query_vars['s'] ?? '')
        );
    }
}
