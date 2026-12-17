<?php

namespace Elcreator\aDataForSeo\Analysis;

use Elcreator\aDataForSeo\Engine\Plans\CoveragePlan;
use Elcreator\aDataForSeo\Integrations\Sites;
use Elcreator\aDataForSeo\Integrations\SSeo;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Project;
use Elcreator\aDataForSeo\Models\Step;
use Elcreator\aDataForSeo\Support\Config;
use Elcreator\aDataForSeo\Support\UrlMap;

/**
 * How many pages a check of the site will meet, known before it is paid for.
 *
 * For a crawl, the last one that reached the end of the site is the best measure: it counts what a crawler
 * finds (lists' further pages, redirects). Without one, the sitemap file, else the published pages.
 */
final class SiteSize
{
    /** Null when nothing is known. Asks nothing over the network: it runs while a manager waits for a price. */
    public static function pages(Project $project): ?int
    {
        $atLeast = 0;
        $last = Job::query()->where('project_id', $project->getKey())->where('kind', 'audit')->where('status', Job::DONE)->orderByDesc('id')->first();

        if ($last !== null && empty($last->result['audit']['blocked'])) {
            $crawled = (int) ($last->result['audit']['pages_crawled'] ?? 0);
            $limit = self::limitOf($last);

            if ($crawled > 0 && $limit !== null && $crawled < $limit) {
                return $crawled;
            }

            $atLeast = $crawled;
        }

        return max(self::listed($project), $atLeast) ?: null;
    }

    /** Pages the site itself lists: its sitemap file, else its published pages. */
    public static function listed(Project $project): int
    {
        $others = Sites::otherHosts($project);
        $urls = array_filter(
            SSeo::sitemapUrls(UrlMap::siteUrl($project), SitemapAnalyser::LIMIT, (string) $project->domain_key, true),
            static fn ($u) => !in_array(preg_replace('/^www\./', '', strtolower((string) parse_url((string) $u, PHP_URL_HOST))), $others, true)
        );

        return count(array_unique($urls)) ?: count(UrlMap::for($project)->urls());
    }

    /** Pages Google is likely to return for `site:`: as many as last time, else all the site has. */
    public static function inGoogle(Project $project): ?int
    {
        $last = Job::query()->where('project_id', $project->getKey())->where('kind', 'coverage')->where('status', Job::DONE)->orderByDesc('id')->first();
        $coverage = (array) ($last?->result['coverage'] ?? []);
        $indexed = (int) ($coverage['indexed'] ?? 0);
        $cutOff = $coverage['partial'] ?? CoveragePlan::isCutOff($indexed, (int) Config::limit('coverage_pages', 3));

        return isset($coverage['indexed']) && !$cutOff ? $indexed : (max(self::listed($project), $indexed) ?: null);
    }

    private static function limitOf(Job $job): ?int
    {
        foreach (Step::query()->where('job_id', $job->getKey())->whereIn('kind', ['gw_submit', 'post'])->get() as $step) {
            $limit = $step->param('body')['maxPages'] ?? $step->param('tasks')[0]['max_crawl_pages'] ?? null;

            if ($limit !== null) {
                return (int) $limit;
            }
        }

        return null;
    }
}
