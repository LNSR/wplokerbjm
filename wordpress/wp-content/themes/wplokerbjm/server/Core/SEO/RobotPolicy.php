<?php

namespace WPLokerBJM\Core\Wordpress\SEO;

use RankMath\Frontend\Head;
use WPLokerBJM\Core\Container\Attributes\Filter;
use WPLokerBJM\Core\Wordpress\Plugins\ThirdParty\Rankmath;
use WPLokerBJM\Services\SEO\RobotService;
use WPLokerBJM\Shared\Utilities\SharedUtils;

class RobotPolicy
{
    public function __construct(private RobotService $robotService) {}

    #[Filter('wp_robots', deferRegisterUntilHook: 'init', registerIf: static function (): bool {
        /**
         * @see Head::__construct() wiped wp_robots
         */
        return !Rankmath::isActive() && \did_filter('rank_math/frontend/robots') === 0;
    })]
    #[Filter('rank_math/frontend/robots', tag: ['rank_math'], deferRegister: true, once: true)]
    public function onPostTypeArchive(array $robots): array
    {
        $robots = $this->robotService->applyNoIndex($robots);
        return $robots;
    }
}
