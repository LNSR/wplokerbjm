<?php

namespace WPLokerBJM\Services\SEO;

use WPLokerBJM\Models\Schema\PostTypes;

class RobotService
{
    public function applyNoIndex(array $robots): array
    {
        if (is_post_type_archive(PostTypes::POST_TYPE_LOWONGAN)) {
            $robots['noindex'] = true;
        }
        $robots = $this->disableIndexAndFollowOnDev($robots);
        return $robots;
    }

    private function disableIndexAndFollowOnDev(array $robots): array
    {
        if (!defined('WP_LOKERBJM_NO_INDEX')) return $robots;

        $robots['noindex'] = true;
        $robots['nofollow'] = true;
        return $robots;
    }
}
