<?php

namespace Elcreator\aDataForSeo\Engine\Plans;

use Elcreator\aDataForSeo\Analysis\SiteSize;
use Elcreator\aDataForSeo\Api\Context;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Project;

/**
 * The technical audit through the gateway: one crawl, one call, issues with stable codes.
 * JavaScript rendering is about ten times the price per page and, as ever, only on request.
 */
final class GatewayAuditPlan extends Plan
{
    public function build(Job $job, Project $project, $client, Context $context): array
    {
        $body = ['site' => $project->host(), 'maxPages' => AuditPlan::limit($job, $project, 5000)];

        if ((bool) ($job->option('javascript') ?? $project->setting('javascript', false))) {
            $body['javascript'] = true;
        }

        $steps = self::gateway('audit_run', 'audit', $body);
        $steps[0]['payload']['expect_pages'] = SiteSize::pages($project);

        return array_merge(
            $steps,
            [['name' => 'audit', 'kind' => 'analyse', 'payload' => ['analyser' => 'gw_audit', 'wait' => 'audit_run_wait']]]
        );
    }
}
