<?php

use Elcreator\aDataForSeo\Analysis\SiteSize;
use Elcreator\aDataForSeo\Models\Issue;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Project;
use Elcreator\aDataForSeo\Models\Step;
use Elcreator\aDataForSeo\Services\Actor;
use Elcreator\aDataForSeo\Services\Jobs;
use Elcreator\aDataForSeo\Services\Projects;
use Elcreator\aDataForSeo\Services\WorkbenchException;
use Elcreator\aDataForSeo\Support\UrlMap;

beforeEach(fn () => adfsReset());

function adfsPages(int $count): void
{
    UrlMap::useProvider(static fn () => array_map(static fn ($i) => ['id' => $i, 'url' => 'https://example.test/' . $i . '/'], range(1, $count)));
}

/** A finished audit that met `$crawled` pages under a limit of `$limit`. */
function adfsPastAudit(Project $project, int $crawled, int $limit, bool $blocked = false): void
{
    $job = Job::query()->create(['project_id' => $project->id, 'user_id' => 1, 'kind' => 'audit', 'status' => Job::DONE, 'result' => ['audit' => ['pages_crawled' => $crawled, 'blocked' => $blocked]]]);
    Step::query()->create(['job_id' => $job->id, 'seq' => 1, 'name' => 'audit_run', 'kind' => 'gw_submit', 'endpoint' => 'x', 'payload' => ['body' => ['maxPages' => $limit]], 'status' => 'done']);
}

it('knows the size of a site before a crawl', function (array $past, ?int $pages) {
    $project = adfsProject();
    adfsPages(60);

    if ($past !== []) {
        adfsPastAudit($project, ...$past);
    }

    expect(SiteSize::pages($project))->toBe($pages);
})->with([
    'its published pages' => [[], 60],
    'a crawl that reached the end knows better' => [[75, 200], 75],
    'a crawl cut off by its limit only says "at least"' => [[200, 200], 200],
    'a small limit says nothing' => [[10, 10], 60],
    'a blocked crawl says nothing' => [[1, 200, true], 60],
]);

describe('through the gateway', function () {
    beforeEach(function () {
        $this->project = adfsGatewayProject();
        $this->gateway = adfsGateway();
        // 0.0002 a page, the bottom is one page: as the gateway answers.
        $this->gateway->quotes['audit'] = static fn (array $body) => [0.0002, round(0.0002 * $body['maxPages'], 6)];
    });

    it('prices the pages the site has, with the limit as the top', function () {
        adfsPages(60);
        $result = (new Jobs())->estimate('audit', $this->project, [], Actor::for(7));

        expect([$result['estimate']->amount, $result['estimate']->low, $result['estimate']->high])->toBe([0.012, 0.012, 0.04])
            ->and($result['pages'])->toMatchArray(['known' => 60, 'limit' => 200, 'part' => false, 'all' => null]);

        $job = (new Jobs())->start('audit', $this->project, [], Actor::for(7));
        $shown = Jobs::present($job, true);

        expect([$shown['estimate'], $shown['estimate_high'], $shown['expected_pages']])->toBe([0.012, 0.04, 60])
            // The crawl itself keeps the limit: pages nobody counted are still checked.
            ->and(Step::query()->where('job_id', $job->id)->where('name', 'audit_run')->first()->param('body')['maxPages'])->toBe(200);
    });

    it('gives one price when the site is larger than the limit, and the price of all of it', function () {
        adfsPages(353);
        $result = (new Jobs())->estimate('audit', $this->project, [], Actor::for(7));

        expect([$result['estimate']->amount, $result['estimate']->high])->toBe([0.04, 0.04])
            ->and($result['pages'])->toBe(['known' => 353, 'limit' => 200, 'part' => true, 'option' => 'crawl_pages', 'value' => 353, 'all' => 0.0706]);

        $all = (new Jobs())->estimate('audit', $this->project, ['crawl_pages' => 353], Actor::for(7));
        expect($all['estimate']->amount)->toBe(0.0706)->and($all['pages'])->toMatchArray(['known' => 353, 'limit' => 353, 'part' => false, 'all' => null]);
    });

    it('holds the limits against the top, not the expected price', function () {
        adfsPages(60);
        $this->project->forceFill(['job_cap' => 0.03])->save();

        expect(fn () => (new Jobs())->start('audit', $this->project, [], Actor::for(7)))->toThrow(WorkbenchException::class);
    });

    it('keeps the gateway’s own range when nothing is known about the site', function () {
        UrlMap::useProvider(static fn () => []);
        $result = (new Jobs())->estimate('audit', $this->project, [], Actor::for(7));

        expect([$result['estimate']->amount, $result['estimate']->high])->toBe([0.0002, 0.04])->and($result['pages'])->toBeNull();
    });
});

it('prices the same way on a DataForSEO account', function () {
    adfsAdmin(1);
    adfsDemoKey();
    adfsPages(60);
    $result = (new Jobs())->estimate('audit', adfsProject(), ['crawl_pages' => 200], Actor::for(1));

    expect([$result['estimate']->amount, $result['estimate']->high])->toBe([0.009, 0.03])->and($result['pages']['known'])->toBe(60);
});

describe('index coverage', function () {
    beforeEach(function () {
        $this->project = adfsGatewayProject();
        // 0.001 for ten results; page p reads p hundreds: the gateway's own formula.
        $this->quote = static fn (array $body) => [0.001, round(0.001 * 5 * $body['maxPages'] * ($body['maxPages'] + 1), 6)];
    });

    it('is priced by the pages the site has, and says when its limit is too small', function (int $site, array $options, array $price, array $pages) {
        adfsPages($site);
        adfsGateway()->quotes['index-coverage'] = $this->quote;
        $result = (new Jobs())->estimate('coverage', $this->project, $options, Actor::for(7));

        expect([$result['estimate']->amount, $result['estimate']->high])->toBe($price)->and($result['pages'])->toMatchArray($pages);
    })->with([
        'a small site' => [45, [], [0.005, 0.06], ['known' => 45, 'limit' => 300, 'part' => false, 'all' => null]],
        // 10 + 20 + 30 tens, and with a fourth page 36 more.
        'more pages than it reads' => [353, [], [0.06, 0.06], ['known' => 353, 'limit' => 300, 'part' => true, 'option' => 'results', 'value' => 400, 'all' => 0.096]],
        'the limit raised for this run' => [353, ['results' => 400], [0.096, 0.1], ['known' => 353, 'limit' => 400, 'part' => false]],
        'more than can be read' => [4000, ['results' => 1000], [0.55, 0.55], ['known' => 4000, 'limit' => 1000, 'part' => true, 'value' => 1000, 'all' => null]],
    ]);

    it('is priced by what Google returned last time', function () {
        adfsPages(250);
        Job::query()->create(['project_id' => $this->project->id, 'user_id' => 7, 'kind' => 'coverage', 'status' => Job::DONE, 'result' => ['coverage' => ['indexed' => 12, 'partial' => false]]]);
        adfsGateway()->quotes['index-coverage'] = $this->quote;

        expect((new Jobs())->estimate('coverage', $this->project, [], Actor::for(7))['estimate']->amount)->toBe(0.002);
    });

    it('does not call pages missing from Google when the list was cut off by the limit', function (int $returned, int $missing, bool $partial) {
        adfsPages(150);
        $this->project->forceFill(['settings' => ['coverage_results' => 100]])->save();
        $seen = Issue::query()->create(['project_id' => $this->project->id, 'source' => 'coverage', 'code' => 'not_indexed', 'severity' => 'high', 'url' => 'https://example.test/1/', 'url_hash' => sha1('https://example.test/1/'), 'details' => [], 'status' => Issue::OPEN]);
        $urls = array_map(static fn ($i) => 'https://example.test/' . $i . '/', range(1, $returned));
        $gateway = adfsGateway(['index-coverage' => ['indexed' => $returned, 'urls' => $urls, 'sitemap' => null, 'extraIndexed' => [], 'domain' => 'example.test', 'pagesChecked' => 1]]);

        $job = adfsDrive((new Jobs())->start('coverage', $this->project, [], Actor::for(7)));

        expect($job->status)->toBe(Job::DONE, (string) $job->error)
            ->and($gateway->tasks['gw-1']['body']['maxPages'])->toBe(1)
            ->and($job->result['coverage']['partial'])->toBe($partial)
            ->and(Issue::query()->where('code', 'not_indexed')->where('status', Issue::OPEN)->count())->toBe($missing)
            ->and($seen->refresh()->status)->toBe(Issue::RESOLVED);
    })->with(['cut off' => [98, 0, true], 'Google ended the list' => [60, 90, false]]);

    it('closes what earlier lists cut off by the limit called missing', function (int $indexed, string $status) {
        Job::query()->create(['project_id' => $this->project->id, 'user_id' => 7, 'kind' => 'coverage', 'status' => Job::DONE, 'result' => ['coverage' => ['indexed' => $indexed]]]);
        $issue = Issue::query()->create(['project_id' => $this->project->id, 'source' => 'coverage', 'code' => 'not_indexed', 'severity' => 'high', 'url' => 'https://example.test/x/', 'url_hash' => 'x', 'details' => [], 'status' => Issue::OPEN]);

        (require dirname(__DIR__, 2) . '/database/migrations/2026_12_17_000001_close_false_findings.php')->up();

        expect($issue->refresh()->status)->toBe($status);
    })->with([[296, Issue::RESOLVED], [140, Issue::OPEN]]);

    it('keeps the setting in whole hundreds', function () {
        adfsAdmin(1);
        expect((new Projects())->update($this->project, ['settings' => ['coverage_results' => 350]], Actor::for(1))->setting('coverage_results'))->toBe(400);
    });
});
