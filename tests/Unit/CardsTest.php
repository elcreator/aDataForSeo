<?php

use Elcreator\aDataForSeo\Analysis\AddressVariants;
use Elcreator\aDataForSeo\Analysis\Audit;
use Elcreator\aDataForSeo\Analysis\ClosedPages;
use Elcreator\aDataForSeo\Fixes\Manual;
use Elcreator\aDataForSeo\Gateway\Client as Gateway;
use Elcreator\aDataForSeo\Http\Controllers\PageController;
use Elcreator\aDataForSeo\Integrations\SSeo;
use Elcreator\aDataForSeo\Models\Issue;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Services\Actor;
use Elcreator\aDataForSeo\Services\Cards;
use Elcreator\aDataForSeo\Services\Jobs;
use Elcreator\aDataForSeo\Services\Reports;
use Elcreator\aDataForSeo\Support\UrlMap;

/**
 * What a card claims must be true of the pages listed on it: their fix, what they share,
 * and whether the redirect is somebody's mistake or the CMS at work.
 */

beforeEach(function () {
    adfsReset();
    $this->project = adfsProject();
});

function adfsCardIssue($project, string $code, string $path, string $fix, array $details = [], ?int $doc = null): Issue
{
    $url = 'https://example.test/' . $path;

    return Issue::query()->create(['project_id' => $project->id, 'source' => 'audit', 'code' => $code, 'severity' => 'low', 'url' => $url, 'url_hash' => sha1($url),
        'document_id' => $doc, 'fix' => $fix, 'details' => $details, 'status' => Issue::OPEN]);
}

/** The documents of the site, as their own addresses. */
function adfsOwnAddresses(array $urls): void
{
    UrlMap::useProvider(static fn () => array_map(static fn ($id, $url) => ['id' => $id + 1, 'url' => $url], array_keys($urls), $urls));
}

it('lists on each card only the pages with that card’s fix', function () {
    foreach (range(1, 10) as $i) {
        adfsCardIssue($this->project, 'title_too_long', 'doc-' . $i, 'seo_fields', [], $i);
    }

    foreach (range(1, 2) as $i) {
        adfsCardIssue($this->project, 'title_too_long', 'list?page=' . $i, 'manual');
    }

    $cards = collect(Cards::for($this->project))->keyBy('fix');
    $urls = static fn (string $fix) => array_column($cards[$fix]['items'], 'url');

    expect($cards)->toHaveCount(2)
        ->and($cards['seo_fields'])->toMatchArray(['count' => 10, 'effort' => 'easy'])
        ->and($cards['manual'])->toMatchArray(['count' => 2, 'effort' => 'hard'])
        ->and($urls('manual'))->toBe(['https://example.test/list?page=1', 'https://example.test/list?page=2'])
        ->and(array_intersect($urls('manual'), $urls('seo_fields')))->toBe([]);
});

it('keeps pages that share a description in one group on one card, whatever each page’s fix is', function () {
    $utm = adfsCardIssue($this->project, 'duplicate_description', 'maker?utm_source=a', 'manual', ['group' => '2']);
    $list = adfsCardIssue($this->project, 'duplicate_description', 'posters', 'seo_fields', ['group' => '1'], 8);
    $page = adfsCardIssue($this->project, 'duplicate_description', 'posters?page=2', 'manual', ['group' => '1']);
    $maker = adfsCardIssue($this->project, 'duplicate_description', 'maker', 'seo_fields', ['group' => '2'], 120);

    $cards = Cards::for($this->project);

    expect($cards)->toHaveCount(1)
        ->and($cards[0])->toMatchArray(['count' => 4, 'fix' => 'seo_fields', 'effort' => 'easy'])
        ->and($cards[0]['groups'])->toBe([
            ['count' => 2, 'items' => [$maker->id, $utm->id]],
            ['count' => 2, 'items' => [$list->id, $page->id]],
        ])
        ->and(array_column($cards[0]['items'], 'id'))->toBe([$maker->id, $utm->id, $list->id, $page->id]);
});

it('cuts a large group short but says how many pages it has', function () {
    foreach (range(1, 12) as $i) {
        adfsCardIssue($this->project, 'duplicate_title', 'doc-' . $i, 'seo_fields', ['group' => '1'], $i);
    }

    $card = Cards::for($this->project)[0];

    expect($card['groups'])->toHaveCount(1)->and($card['groups'][0]['count'])->toBe(12)->and($card['items'])->toHaveCount(8);
});

it('lists a finding stored before groups were recorded on its own', function () {
    adfsCardIssue($this->project, 'duplicate_title', 'a', 'seo_fields', ['pages' => 2], 1);
    adfsCardIssue($this->project, 'duplicate_title', 'b', 'seo_fields', ['pages' => 2], 2);

    expect(array_column(Cards::for($this->project)[0]['groups'], 'count'))->toBe([1, 1]);
});

it('tells the CMS’s own closing slash redirect from a link to a moved page', function (string $url, bool $strict, string $code) {
    AdfsTestCore::$config['seostrict'] = $strict;
    adfsOwnAddresses(['https://example.test/activities/', 'https://example.test/about']);

    expect(Audit::redirectCode($url, UrlMap::for($this->project)))->toBe($code);
})->with([
    'the slash is missing' => ['https://example.test/activities', true, 'slash_redirect'],
    'the slash is extra' => ['https://example.test/about/', true, 'slash_redirect'],
    'the query is kept' => ['https://example.test/activities?page=2', true, 'slash_redirect'],
    'strict URLs are off: something else redirects' => ['https://example.test/activities', false, 'internal_redirect'],
    'not a document' => ['https://example.test/old-activities', true, 'internal_redirect'],
    'the document’s own address' => ['https://example.test/activities/', true, 'internal_redirect'],
    'another protocol' => ['http://example.test/activities', true, 'internal_redirect'],
    'another host' => ['https://www.example.test/activities', true, 'internal_redirect'],
]);

it('names the setting behind a closing slash redirect', function () {
    adfsCardIssue($this->project, 'slash_redirect', 'activities', 'manual', ['sources' => [['url' => 'https://example.test/', 'id' => 1]]]);

    expect(Manual::instructions('slash_redirect'))->toContain('Use SEO Strict URLs')->not->toBe(Manual::instructions('internal_redirect'))
        ->and(Manual::instructions('internal_redirect'))->toContain('Linked from')
        ->and(Cards::for($this->project)[0]['effort'])->toBe('easy');
});

it('maps the gateway’s redirects and puts its duplicates back into groups', function () {
    config(['cms.settings.aDataForSeo.queue.driver' => 'system']);
    AdfsTestCore::$config['seostrict'] = true;
    $this->project->delete();
    $project = adfsGatewayProject();
    adfsOwnAddresses(['https://example.test/activities/', 'https://example.test/posters/']);
    $issue = static fn (string $code, string $path, array $details) => ['code' => $code, 'severity' => 'medium', 'url' => 'https://example.test/' . $path, 'details' => $details];

    Gateway::useTransport(new AdfsFakeGateway(['audit' => ['site' => 'example.test', 'pagesCrawled' => 9, 'blocked' => false, 'issues' => [
        $issue('description_duplicate', 'posters/', ['pages' => 2]),
        $issue('title_too_long', 'posters/', ['length' => 90]),
        $issue('title_too_long', 'posters/?page=2', ['length' => 90]),
        $issue('title_duplicate', 'x', ['pages' => 2]),
        $issue('description_duplicate', 'posters/?page=2', ['pages' => 2]),
        $issue('title_duplicate', 'y', ['pages' => 2]),
        $issue('description_duplicate', 'a', ['pages' => 2]),
        $issue('description_duplicate', 'b', ['pages' => 2]),
        $issue('description_duplicate', 'c', ['pages' => 3]),
        $issue('description_duplicate', 'c?page=2', ['pages' => 3]),
        $issue('description_duplicate', 'd', ['pages' => 3]),
        $issue('internal_redirect', 'activities', ['status' => 301]),
        $issue('internal_redirect', 'moved', ['status' => 301]),
    ]]]));
    $job = adfsDrive((new Jobs())->start('audit', $project, [], Actor::for(7)));
    $groups = Issue::query()->where('code', 'duplicate_description')->orderBy('id')->get()->map(static fn (Issue $i) => $i->detail('group'))->all();

    expect($job->status)->toBe(Job::DONE, (string) $job->error)
        // Group 1 is one list and its second page: nothing to fix.
        ->and($groups)->toBe(['2', '2', '3', '3'])
        ->and(Issue::query()->where('code', 'duplicate_description')->pluck('url')->all())->toBe(['https://example.test/a', 'https://example.test/b', 'https://example.test/c', 'https://example.test/d'])
        ->and(Issue::query()->where('code', 'title_too_long')->pluck('url')->all())->toBe(['https://example.test/posters/'])
        ->and(Issue::query()->where('code', 'duplicate_title')->get()->map(static fn (Issue $i) => $i->detail('group'))->all())->toBe(['1', '1'])
        ->and(Issue::query()->where('code', 'slash_redirect')->pluck('url')->all())->toBe(['https://example.test/activities'])
        ->and(Issue::query()->where('code', 'internal_redirect')->pluck('url')->all())->toBe(['https://example.test/moved']);
});

it('names no missing title or description on an address that only redirects', function () {
    adfsAdmin(1);
    adfsDemoKey();
    AdfsTestCore::$config['seostrict'] = true;
    array_map('adfsDocument', ['pronajem-byty-atlantida', 'prodej-domy-avalon', 'apartments-for-rent-atlantis', 'kontakty']);
    $job = (new Jobs())->start('audit', $this->project, [], Actor::for(1));
    $job = $job->status === Job::AWAITING_APPROVAL ? (new Jobs())->approve($job, Actor::for(1)) : $job;
    $job = adfsDrive($job);
    $redirects = Issue::query()->whereIn('code', ['slash_redirect', 'internal_redirect'])->pluck('url', 'code')->all();

    expect($job->status)->toBe(Job::DONE, (string) $job->error)
        ->and(array_keys($redirects))->toEqualCanonicalizing(['slash_redirect', 'internal_redirect'])
        ->and(Issue::query()->whereIn('url', array_values($redirects))->count())->toBe(2)
        ->and(collect(Cards::for($this->project))->firstWhere('code', 'duplicate_description')['groups'])->toHaveCount(2);
});

it('reads a paged or tracked address as the page it belongs to, and nothing else', function (string $url, string $clean) {
    expect(AddressVariants::clean($url))->toBe($clean);
})->with([
    ['https://example.test/a/?page=2', 'https://example.test/a/'],
    ['https://example.test/a/?utm_source=x&utm_medium=y', 'https://example.test/a/'],
    ['https://example.test/a/?color=red&docs_page=3&gclid=1', 'https://example.test/a/?color=red'],
    ['https://example.test/a/?page=contacts', 'https://example.test/a/?page=contacts'],
    ['https://example.test/index.php?id=12', 'https://example.test/index.php?id=12'],
    ['https://example.test/a/', 'https://example.test/a/'],
]);

it('keeps a finding on a variant when the page itself does not have it', function () {
    $issues = [['code' => 'title_too_long', 'url' => 'https://example.test/a?page=2'], ['code' => 'broken_page', 'url' => 'https://example.test/b'], ['code' => 'broken_page', 'url' => 'https://example.test/b?page=2']];

    expect(AddressVariants::withoutRepeats($issues))->toBe($issues);
});

it('links an address to the manager’s editor, never to the page itself', function () {
    $js = implode("\n", adfsSources('views'));

    expect(PageController::viewData('/manager/modules/x', 'token')['editUrl'])->toEndWith('/manager/?a=27&id=')
        ->and($js)->toContain("CFG.editUrl + encodeURIComponent(documentId), target: 'main'")
        ->and($js)->not->toContain('href: url,');
});

it('opens the document of a further page, of a tagged address and of the page holding a link', function () {
    adfsOwnAddresses(['https://example.test/', 'https://example.test/activities/', 'https://example.test/worksheet-maker/']);
    AdfsTestCore::$config['friendly_urls'] = 1;
    $hidden = adfsDocument('hidden', ['published' => 0]);

    foreach (['activities/?page=2', 'worksheet-maker?utm_source=home_banner&utm_medium=banner', 'activities/ → https://example.test/gone', 'activities/?q=cats', 'hidden', 'sitemap.xml', 'index.php?id=77'] as $path) {
        adfsCardIssue($this->project, 'audit_other', $path, 'manual');
    }

    $expected = [2, 3, 2, 2, $hidden, null, null];

    expect(array_column(Cards::for($this->project)[0]['items'], 'edit_id'))->toBe($expected)
        ->and(array_column(array_reverse(Reports::issues($this->project)['issues']), 'edit_id'))->toBe($expected);
});

it('says nothing about search for a page whose document is not searchable, and still reports what breaks on it', function () {
    $account = adfsDocument('account', ['searchable' => 0]);
    $open = adfsDocument('open');
    UrlMap::useProvider(static fn () => [['id' => $account, 'url' => 'https://example.test/account/'], ['id' => $open, 'url' => 'https://example.test/open/']]);
    $join = 'https://example.test/account/?join=1&back=%2Factivities%2Fa%2F';
    $issue = static fn (string $code, string $url, array $details = []) => ['code' => $code, 'url' => $url, 'details' => $details];

    $kept = ClosedPages::without([
        $issue('non_indexable', $join),
        $issue('empty_description', 'https://example.test/account/'),
        $issue('duplicate_title', 'https://example.test/account/', ['group' => '1', 'pages' => 2]),
        $issue('duplicate_title', 'https://example.test/open/', ['group' => '1', 'pages' => 2]),
        $issue('non_indexable', 'https://example.test/open/'),
        $issue('broken_link', $join . ' → https://example.test/gone'),
    ], UrlMap::for($this->project));

    expect(array_column(AddressVariants::withoutRepeats($kept), 'url', 'code'))->toBe([
        'non_indexable' => 'https://example.test/open/',
        'broken_link' => $join . ' → https://example.test/gone',
    ]);
});

it('closes the findings earlier versions stored by mistake when the plugin is updated', function () {
    $account = adfsDocument('account', ['searchable' => 0]);
    UrlMap::useProvider(static fn () => [['id' => $account, 'url' => 'https://example.test/account/'], ['id' => 900, 'url' => 'https://example.test/terms/'], ['id' => 901, 'url' => 'https://example.test/list/']]);
    $mail = 'https://example.test/cdn-cgi/l/email-protection';

    foreach ([['non_indexable', 'account/?join=1'], ['broken_link', 'terms/ → ' . $mail], ['title_too_long', 'list/?page=2'], ['title_too_long', 'list/'], ['non_indexable', 'terms/']] as [$code, $path]) {
        adfsCardIssue($this->project, $code, $path, 'manual', $code === 'broken_link' ? ['to' => $mail] : []);
    }

    (require dirname(__DIR__, 2) . '/database/migrations/2026_12_17_000001_close_false_findings.php')->up();

    expect(Issue::query()->where('status', Issue::OPEN)->orderBy('id')->pluck('url')->all())->toBe(['https://example.test/list/', 'https://example.test/terms/']);
});

describe('sSeo’s own settings', function () {
    beforeEach(function () {
        $this->seo = new AdfsFakeSeo();
        SSeo::fake($this->seo);
        AdfsTestCore::$config['server_protocol'] = 'https';
        AdfsTestCore::$config['seostrict'] = 1;
    });

    afterEach(fn () => SSeo::fake(null));

    it('takes the pagination parameter from them', function () {
        expect(AddressVariants::clean('https://example.test/list/?sheet=3'))->toBe('https://example.test/list/?sheet=3');

        $this->seo->settings['paginates_get'] = 'sheet';
        expect(AddressVariants::clean('https://example.test/list/?sheet=3'))->toBe('https://example.test/list/')
            ->and(AddressVariants::clean('https://example.test/list/?sheet=a3'))->toBe('https://example.test/list/?sheet=a3');
    });

    it('keeps quiet about addresses with a parameter they close, and not about the page itself', function () {
        $this->seo->settings['noindex_get'] = ['', 'join', 'back'];
        adfsOwnAddresses(['https://example.test/account/']);
        $issues = array_map(static fn ($path) => ['code' => 'non_indexable', 'url' => 'https://example.test/account/' . $path, 'details' => []], ['?join=1', '', '?sort=a%2Cb', '?sort=a']);

        expect(array_column(ClosedPages::without($issues, UrlMap::for($this->project)), 'url'))->toBe(['https://example.test/account/', 'https://example.test/account/?sort=a']);
    });

    it('tells their protocol and www redirects from a link to a moved page', function (int $www, string $own, string $url, string $code) {
        $this->seo->settings['manage_www'] = $www;
        adfsOwnAddresses([$own]);

        expect(Audit::redirectCode($url, UrlMap::for($this->project)))->toBe($code);
    })->with([
        'http' => [0, 'https://example.test/a/', 'http://example.test/a/', 'host_redirect'],
        'http without the slash' => [0, 'https://example.test/a/', 'http://example.test/a?page=2', 'host_redirect'],
        'www is dropped' => [1, 'https://example.test/a/', 'https://www.example.test/a/', 'host_redirect'],
        'www is added' => [2, 'https://www.example.test/a/', 'https://example.test/a/', 'host_redirect'],
        'www is ignored' => [0, 'https://example.test/a/', 'https://www.example.test/a/', 'internal_redirect'],
        'only the slash' => [1, 'https://example.test/a/', 'https://example.test/a', 'slash_redirect'],
        'a page that moved' => [1, 'https://example.test/a/', 'http://example.test/old/', 'internal_redirect'],
    ]);

    it('builds the site’s addresses in the form they redirect to, development ones aside', function () {
        $this->seo->settings['manage_www'] = 2;

        expect(UrlMap::baseUrl($this->project->forceFill(['domain' => 'example.test'])))->toBe('https://www.example.test')
            ->and(UrlMap::baseUrl($this->project->forceFill(['domain' => 'localhost:8080'])))->toBe('http://localhost:8080')
            ->and(SSeo::canonicalHost('http://www.example.test/a?b=1'))->toBe('https://www.example.test/a?b=1');
    });
});

it('does not report the address Cloudflare hides an email behind', function () {
    $mail = 'https://example.test/cdn-cgi/l/email-protection';
    $real = ['code' => 'broken_link', 'url' => 'https://example.test/terms/ → https://example.test/gone', 'details' => ['to' => 'https://example.test/gone']];

    expect(AddressVariants::withoutRepeats([
        ['code' => 'broken_link', 'url' => 'https://example.test/terms/ → ' . $mail, 'details' => ['to' => $mail]],
        ['code' => 'broken_page', 'url' => $mail, 'details' => []],
        $real,
    ]))->toBe([$real]);
});

it('keeps a duplicate whose partners the answer does not name', function () {
    $issues = [['code' => 'duplicate_title', 'url' => 'https://example.test/a', 'details' => ['group' => '1', 'pages' => 3]]];

    expect(AddressVariants::withoutRepeats($issues))->toBe($issues);
});
