<?php

namespace Elcreator\aDataForSeo\Services;

use Elcreator\aDataForSeo\Analysis\IssueBook;
use Elcreator\aDataForSeo\Analysis\LinkTracer;
use Elcreator\aDataForSeo\Models\Issue;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Keyword;
use Elcreator\aDataForSeo\Models\Project;
use Elcreator\aDataForSeo\Models\Target;
use Elcreator\aDataForSeo\Support\Lang;
use Elcreator\aDataForSeo\Support\UrlMap;
use Illuminate\Support\Collection;

/**
 * The home page: one card per finding, sorted by expected effect — what is
 * wrong, why it matters, how hard the fix is, and the button. Plain words,
 * no difficulty numbers; empty states say what will appear and when.
 */
final class Cards
{
    /** Effort of the fix behind each finding, for the beginner's easy/medium/hard. */
    private const EFFORT = [
        'seo_fields' => 'easy', 'redirect' => 'easy', 'draft' => 'medium', 'manual' => 'hard',
    ];

    /** Codes whose by-hand instruction does not take a developer. */
    private const EFFORT_BY_CODE = ['slash_redirect' => 'easy', 'host_redirect' => 'easy', 'soft_404' => 'medium', 'broken_link' => 'medium', 'internal_redirect' => 'medium', 'no_h1' => 'medium'];

    /**
     * Findings about several pages at once. Only the pages of one group share the value, so the
     * groups stay whole: one card per code, whatever the fix of each page is.
     */
    private const GROUPED = ['duplicate_title', 'duplicate_description'];

    private const SAMPLE = 8;

    /** @return array<int, array<string, mixed>> */
    public static function for(Project $project): array
    {
        $cards = [];

        // A redirect made by a setting is worth a line only with the page that links to the other form.
        $open = static fn () => Issue::query()->where('project_id', $project->getKey())->where('status', Issue::OPEN)
            ->where(static fn ($q) => $q->whereNotIn('code', LinkTracer::BY_SETTING)->orWhere('details', 'like', '%"sources":[{%'));

        $groups = $open()->whereNotIn('code', self::GROUPED)
            ->selectRaw('code, severity, fix, COUNT(*) as n')->groupBy('code', 'severity', 'fix')->get();

        foreach ($groups as $group) {
            $items = $open()->where('code', $group->code)->where('severity', $group->severity)->where('fix', $group->fix)
                ->orderBy('id')->limit(self::SAMPLE)->get();
            $cards[] = self::issueCard((string) $group->code, (string) $group->severity, (string) ($group->fix ?: 'manual'), (int) $group->n, $items);
        }

        $shared = Issue::query()->where('project_id', $project->getKey())->where('status', Issue::OPEN)
            ->whereIn('code', self::GROUPED)->orderBy('id')->get()
            ->groupBy(static fn (Issue $i) => $i->code . '|' . $i->severity);

        foreach ($shared as $issues) {
            $cards[] = self::groupedCard($issues);
        }

        $map = UrlMap::for($project);

        foreach ($cards as &$card) {
            foreach ($card['items'] as &$item) {
                $item['edit_id'] = $item['document_id'] ?? $map->documentOf((string) $item['url']);
            }

            unset($item);
        }

        unset($card);

        foreach (Target::query()->where('project_id', $project->getKey())->where('tier', 'P1')
            ->whereIn('status', [Target::MISSING, Target::NEEDS_LOCALE])->whereNull('document_id')
            ->orderByDesc('score')->limit(10)->get() as $target) {
            $keyword = $target->primary_keyword_id ? Keyword::query()->find($target->primary_keyword_id) : null;

            $cards[] = [
                'type' => 'target',
                'code' => $target->status === Target::NEEDS_LOCALE ? 'needs_locale' : 'missing_page',
                'severity' => 'high',
                'count' => 1,
                'fix' => 'draft',
                'effort' => $target->status === Target::NEEDS_LOCALE ? 'hard' : 'medium',
                // Searches that ask for this page, explicit or not (a "houses atlantis" without "for sale" still counts).
                'title' => Lang::get('aDataForSeo::global.card_missing_page_title', ['keyword' => (string) ($keyword?->keyword ?? $target->proposed_url), 'demand' => (int) $target->demand_real + (int) $target->demand_ambiguous]),
                'why' => Lang::get('aDataForSeo::global.card_' . ($target->status === Target::NEEDS_LOCALE ? 'needs_locale' : 'missing_page') . '_why'),
                'effect' => 2500 + min(1499, (int) round((float) $target->score / 10)),
                'target' => Reports::presentTarget($target),
            ];
        }

        usort($cards, static fn ($a, $b) => $b['effect'] <=> $a['effect']);

        return $cards;
    }

    /** @param Collection<int, Issue> $items the sample shown on the card */
    private static function issueCard(string $code, string $severity, string $fix, int $n, Collection $items): array
    {
        return [
            'type' => 'issue',
            'code' => $code,
            'severity' => $severity,
            'count' => $n,
            'fix' => $fix,
            'effort' => self::EFFORT_BY_CODE[$code] ?? self::EFFORT[$fix] ?? 'hard',
            'title' => Lang::get('aDataForSeo::global.card_' . $code . '_title', ['n' => $n]),
            'why' => Lang::get('aDataForSeo::global.card_' . $code . '_why'),
            'effect' => (IssueBook::SEVERITIES[$severity] ?? 1) * 1000 + min(999, $n * 10),
            'items' => $items->map(static fn (Issue $i) => [
                'id' => (int) $i->getKey(),
                'code' => $i->code,
                'url' => $i->url,
                'document_id' => $i->document_id,
                'fix' => $i->fix,
                'details' => $i->details,
            ])->values()->all(),
        ];
    }

    /**
     * One card with its pages in groups; `groups` names the items of each group by issue id. A
     * finding stored before groups were recorded stands alone until the next audit.
     *
     * @param Collection<int, Issue> $issues open findings of one code and severity
     */
    private static function groupedCard(Collection $issues): array
    {
        $groups = $issues->groupBy(static fn (Issue $i) => $i->detail('group') !== null ? 'g' . $i->detail('group') : 'i' . $i->getKey());
        $items = new Collection();
        $shown = [];

        foreach ($groups->take(self::SAMPLE) as $group) {
            // The pages with a button first: changing one of them can be all the group needs.
            $sample = $group->sortBy(static fn (Issue $i) => ($i->fix ?: 'manual') === 'manual' ? 1 : 0)->take(self::SAMPLE)->values();
            $items = $items->concat($sample);
            $shown[] = ['count' => $group->count(), 'items' => $sample->map(static fn (Issue $i) => (int) $i->getKey())->all()];
        }

        $fixable = $issues->first(static fn (Issue $i) => ($i->fix ?: 'manual') !== 'manual');
        $first = $issues->first();

        return self::issueCard((string) $first->code, (string) $first->severity, (string) ($fixable?->fix ?? 'manual'), $issues->count(), $items) + ['groups' => $shown];
    }

    /** What the empty home page says: nothing run yet, or running, or all clear. */
    public static function state(Project $project): array
    {
        $jobs = Job::query()->where('project_id', $project->getKey());

        return [
            'ever_ran' => (clone $jobs)->where('status', Job::DONE)->exists(),
            'running' => (clone $jobs)->whereIn('status', array_merge(Job::ACTIVE, [Job::AWAITING_APPROVAL]))->count(),
            'last_done' => (clone $jobs)->where('status', Job::DONE)->orderByDesc('finished_at')->value('finished_at'),
            'kinds_done' => (clone $jobs)->where('status', Job::DONE)->distinct()->pluck('kind')->all(),
        ];
    }
}
