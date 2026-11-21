<?php

namespace WPLokerBJM\Core\Wordpress\SEO;

use RankMath\Frontend\Head;
use WPLokerBJM\Core\Container\Attributes\Filter;
use WPLokerBJM\Core\Wordpress\Plugins\ThirdParty\Rankmath;
use WPLokerBJM\Presenters\Page\Homepage\Components\SearchForm;
use WPLokerBJM\Services\SEO\RobotService;
use WPLokerBJM\Shared\Utilities\SharedUtils;

class RobotPolicy
{
    public function __construct(private RobotService $robotService) {}

    /**
     * 'wp_robots' may be removed by @see Head::__construct
     * during @see SearchForm::getSearchFormJobsProps() doesn't need/use archive page, hence index disabled for it
     * @param array $robots
     * @return array
     */
    #[Filter('wp_robots')]
    #[Filter('rank_math/frontend/robots', 11, tag: ['rank_math'], deferRegister: true, once: true)]
    public function onPostTypeArchive(array $robots): array
    {
        $robots = $this->robotService->applyNoIndex($robots);
        return $robots;
    }
}
