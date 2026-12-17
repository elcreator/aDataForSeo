<?php

namespace Elcreator\aDataForSeo\Engine\Plans;

use Elcreator\aDataForSeo\Analysis\SiteSize;
use Elcreator\aDataForSeo\Api\Client;
use Elcreator\aDataForSeo\Api\Context;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Project;
use Elcreator\aDataForSeo\Support\Config;

/**
 * Technical audit: one OnPage crawl (paid per page), then its reports, which
 * are free once the crawl is paid for. JavaScript rendering costs about ten
 * times as much and is used only when a professional turns it on.
 */
final class AuditPlan extends Plan
{
    /** The setting's top, which also means "the whole site". */
    public const MAX_PAGES = 10000;

    /**
     * The `max_crawl_pages` of one audit. A number chosen by hand is used as it is. For "the whole site" it
     * follows the size known now, with room for pages nobody listed: the price of the limit is taken in advance
     * (the rest comes back after the crawl), so 10000 for a 50-page site would need $1.50 on the balance.
     */
    public static function limit(Job $job, Project $project, int $top = self::MAX_PAGES): int
    {
        $chosen = (int) ($job->option('crawl_pages') ?? $project->setting('crawl_pages') ?? Config::limit('crawl_pages', self::MAX_PAGES));

        if ($job->option('crawl_pages') === null && $chosen >= self::MAX_PAGES) {
            $chosen = max(1000, 3 * (int) SiteSize::pages($project));
        }

        return max(1, min($top, $chosen));
    }

    public function build(Job $job, Project $project, ?Client $client, Context $context): array
    {
        $javascript = (bool) ($job->option('javascript') ?? $project->setting('javascript', false));
        $read = static fn (string $name, string $endpoint, array $task, bool $optional = true) => [
            'name' => $name, 'kind' => 'live', 'endpoint' => $endpoint,
            'payload' => ['ref' => 'crawl', 'tasks' => [$task + ['id' => '$ref']], 'optional' => $optional],
        ];

        return [
            ['name' => 'crawl', 'kind' => 'post', 'endpoint' => 'on_page/task_post', 'payload' => ['tasks' => [[
                'target' => $project->host(),
                'max_crawl_pages' => self::limit($job, $project),
                'load_resources' => false,
                'enable_javascript' => $javascript,
                'store_raw_html' => false,
                'check_spell' => false,
                'calculate_keyword_density' => false,
            ]], 'expect_pages' => SiteSize::pages($project)]],
            ['name' => 'crawl_wait', 'kind' => 'wait', 'payload' => ['of' => 'crawl']],
            ['name' => 'summary', 'kind' => 'live', 'endpoint' => 'on_page/summary/{id}', 'payload' => ['ref' => 'crawl', 'get' => true]],
            array_replace_recursive($read('pages', 'on_page/pages', ['limit' => 1000], false), ['payload' => ['paged' => true]]),
            $read('dup_title', 'on_page/duplicate_tags', ['type' => 'duplicate_title', 'limit' => 1000]),
            $read('dup_description', 'on_page/duplicate_tags', ['type' => 'duplicate_description', 'limit' => 1000]),
            $read('non_indexable', 'on_page/non_indexable', ['limit' => 1000]),
            $read('redirect_chains', 'on_page/redirect_chains', ['limit' => 1000]),
            $read('broken_links', 'on_page/links', ['limit' => 1000, 'filters' => [['is_broken', '=', true]]]),
            ['name' => 'audit', 'kind' => 'analyse', 'payload' => ['analyser' => 'audit']],
        ];
    }
}
