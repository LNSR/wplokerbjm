<?php

namespace WPLokerBJM\Services\GraphQL;

use ThemeData;
use WPLokerBJM\Core\Wordpress\Theme\ThemeHooks;

/**
 * @phpstan-import-type ThemeData from ThemeHooks
 */
class GraphQLThemeData
{
    public function __construct(private ThemeHooks $themeData) {}

    /**
     * @return ThemeData
     */
    public function createThemeData(): array
    {
        return $this->themeData->themeData(); //Cached Internally
    }
}
