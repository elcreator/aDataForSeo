<?php

use Elcreator\aDataForSeo\Analysis\AddressVariants;
use Elcreator\aDataForSeo\Analysis\ClosedPages;
use Elcreator\aDataForSeo\Engine\Plans\CoveragePlan;
use Elcreator\aDataForSeo\Models\Issue;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Project;
use Elcreator\aDataForSeo\Models\Target;
use Elcreator\aDataForSeo\Support\Config;
use Elcreator\aDataForSeo\Support\UrlMap;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Closes the stored findings that audits no longer report (pages kept out of search, Cloudflare's
 * own addresses, further pages of a list), so that they go without paying for another crawl.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('adfs_issues') || !Schema::hasTable('site_content')) {
            return;
        }

        // Their button would have closed the whole page, not only its address with parameters.
        Issue::query()->where('code', 'indexed_not_in_sitemap')->where('fix', 'seo_fields')->update(['fix' => 'manual']);

        foreach (Project::query()->get() as $project) {
            // The list of pages in Google ended at the limit: the pages after it were called "not in Google" for that alone.
            $coverage = (array) (Job::query()->where('project_id', $project->getKey())->where('kind', 'coverage')->where('status', Job::DONE)->orderByDesc('id')->first()?->result['coverage'] ?? []);

            if (!isset($coverage['partial']) && CoveragePlan::isCutOff((int) ($coverage['indexed'] ?? 0), (int) Config::limit('coverage_pages', 3))) {
                Issue::query()->where('project_id', $project->getKey())->where('code', 'not_indexed')->where('status', Issue::OPEN)->update(['status' => Issue::RESOLVED]);
                Target::query()->where('project_id', $project->getKey())->where('status', Target::NOT_INDEXED)->update(['status' => Target::EXISTS]);
            }

            $stored = Issue::query()->where('project_id', $project->getKey())->where('status', Issue::OPEN)->whereIn('source', ['audit', 'coverage'])->orderBy('id')->get()
                ->map(static fn (Issue $i) => ['id' => $i->getKey(), 'code' => $i->code, 'url' => $i->url, 'document_id' => $i->document_id, 'details' => (array) $i->details]);

            try {
                $kept = AddressVariants::withoutRepeats(ClosedPages::without($stored->all(), UrlMap::for($project)));
            } catch (Throwable) {
                continue; // The next audit closes them; an update must not stop here.
            }

            $gone = array_diff($stored->pluck('id')->all(), array_column($kept, 'id'));

            foreach (array_chunk($gone, 500) as $ids) {
                Issue::query()->whereIn('id', $ids)->update(['status' => Issue::RESOLVED]);
            }
        }
    }

    public function down(): void
    {
    }
};
