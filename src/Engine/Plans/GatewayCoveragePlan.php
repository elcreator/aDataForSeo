<?php

namespace Elcreator\aDataForSeo\Engine\Plans;

use Elcreator\aDataForSeo\Api\Context;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Project;

/**
 * Index coverage through the gateway: the sitemap is read here as ever, one gateway call
 * lists the site's own pages Google shows, and the analysis compares the two. No `$client`:
 * the gateway client belongs to the slice that runs the steps, never to the plan.
 */
final class GatewayCoveragePlan extends Plan
{
    public function build(Job $job, Project $project, $client, Context $context): array
    {
        $size = CoveragePlan::size($job, $project);
        $steps = self::gateway('cov', 'index-coverage', ['domain' => $project->host(), 'maxPages' => CoveragePlan::pages($job, $project)]);

        if ($size !== null && $size['expect'] !== null) {
            $steps[0]['payload']['expect_results'] = $size['expect'];
        }

        return array_merge(
            [['name' => 'sitemap', 'kind' => 'analyse', 'payload' => ['analyser' => 'sitemap', 'size' => $size]]],
            $steps,
            [['name' => 'coverage', 'kind' => 'analyse', 'payload' => ['analyser' => 'gw_coverage', 'wait' => 'cov_wait']]]
        );
    }
}
