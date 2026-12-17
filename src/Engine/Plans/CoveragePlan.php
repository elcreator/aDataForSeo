<?php

namespace Elcreator\aDataForSeo\Engine\Plans;

use Elcreator\aDataForSeo\Analysis\SiteSize;
use Elcreator\aDataForSeo\Api\Client;
use Elcreator\aDataForSeo\Api\Context;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Project;
use Elcreator\aDataForSeo\Support\Config;

/**
 * Index coverage: the sitemap against what Google returns for `site:`.
 * The cheapest health check there is, and the beginner's first card.
 * The coverage analyser adds another page of results while they continue,
 * up to the job's or the project's limit, else `limits.coverage_pages`.
 */
final class CoveragePlan extends Plan
{
    public const DEPTH = 100;
    public const MAX_PAGES = 10;

    /** Pages of 100 results this check may read. */
    public static function pages(Job $job, Project $project): int
    {
        $results = $job->option('results') ?? $project->setting('coverage_results');

        return max(1, min(self::MAX_PAGES, $results === null ? (int) Config::limit('coverage_pages', 3) : (int) ceil((int) $results / self::DEPTH)));
    }

    /** Enough pages came back to fill the limit (Google leaves a few out of each hundred): there may be more. */
    public static function isCutOff(int $indexed, int $pages): bool
    {
        return $indexed >= $pages * self::DEPTH * 0.9;
    }

    /** What the dialog says about size: pages the site lists, results read, and what it takes to read them all. */
    public static function size(Job $job, Project $project): ?array
    {
        $listed = SiteSize::listed($project);

        return $listed === 0 ? null : [
            'listed' => $listed, 'limit' => self::pages($job, $project) * self::DEPTH,
            // One result more than there are pages shows that the list has ended.
            'enough' => min(self::MAX_PAGES, (int) ceil((max($listed, (int) SiteSize::inGoogle($project)) + 1) / self::DEPTH)) * self::DEPTH,
            'expect' => SiteSize::inGoogle($project),
        ];
    }

    public function build(Job $job, Project $project, ?Client $client, Context $context): array
    {
        $market = self::primaryMarket($project);

        return array_merge(
            [['name' => 'sitemap', 'kind' => 'analyse', 'payload' => ['analyser' => 'sitemap', 'size' => self::size($job, $project)]]],
            self::serp('site1', [self::serpTask('site:' . $project->host(), (int) $market['location_code'], (string) $market['languages'][0], self::DEPTH)]),
            [['name' => 'coverage', 'kind' => 'analyse', 'payload' => ['analyser' => 'coverage', 'page' => 1]]]
        );
    }
}
