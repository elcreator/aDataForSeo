<?php

use Elcreator\aDataForSeo\Analysis\LinkTracer;
use Elcreator\aDataForSeo\Integrations\SSeo;
use Elcreator\aDataForSeo\Models\Issue;
use Elcreator\aDataForSeo\Services\Cards;
use Elcreator\aDataForSeo\Services\Jobs;
use Elcreator\aDataForSeo\Support\UrlMap;

const SITE = 'https://example.test';

beforeEach(function () {
    adfsReset();
    $this->project = adfsProject();
});

afterEach(fn () => LinkTracer::useFetcher(null));

/**
 * The site: path => html of a page, or [status, location].
 *
 * \param string[] $documents the paths that are documents, ids from 1
 */
function adfsSite(array $documents, array $answers): ArrayObject
{
    $asked = new ArrayObject();
    UrlMap::useProvider(static fn () => array_map(static fn ($i, $path) => ['id' => $i + 1, 'url' => SITE . $path], array_keys($documents), $documents));
    LinkTracer::useFetcher(static function (string $url) use ($answers, $asked): ?array {
        $asked[] = $url;
        $answer = $answers[$url] ?? $answers[substr($url, strlen(SITE))] ?? [404, ''];

        return is_string($answer) ? ['status' => 200, 'location' => '', 'body' => $answer] : ['status' => $answer[0], 'location' => $answer[1], 'body' => ''];
    });

    return $asked;
}

function adfsFound($project, string $code, string $url, string $status = Issue::OPEN, array $details = []): Issue
{
    return Issue::query()->create(['project_id' => $project->id, 'source' => 'audit', 'code' => $code, 'severity' => 'low', 'url' => SITE . $url, 'url_hash' => sha1(SITE . $url),
        'fix' => 'manual', 'details' => $details, 'status' => $status]);
}

it('calls a redirect that ends in "not found" a soft 404 and names the page with the link', function () {
    adfsSite(['/', '/about/', '/kits/snowman/'], [
        '/' => '<a href="/about/">About</a>', '/about/' => '<a href="/">Home</a>',
        '/kits/snowman/' => '<a class="b" href=\'/files/snowman/snowman.pdf\'>PDF</a>',
        '/files/snowman/snowman.pdf' => [301, '/files/snowman/snowman.pdf/'],
    ]);
    $issue = adfsFound($this->project, 'internal_redirect', '/files/snowman/snowman.pdf');

    LinkTracer::run($this->project, 10);
    $issue->refresh();

    expect($issue->code)->toBe('soft_404')->and($issue->severity)->toBe('medium')->and($issue->status)->toBe(Issue::OPEN)
        ->and($issue->detail('end'))->toBe(['status' => 404, 'url' => SITE . '/files/snowman/snowman.pdf/'])
        ->and($issue->detail('correct'))->toBeNull()
        ->and($issue->detail('sources'))->toBe([['url' => SITE . '/kits/snowman/', 'id' => 3]])
        ->and(Cards::for($this->project)[0]['code'])->toBe('soft_404')
        ->and(Cards::for($this->project)[0]['effort'])->toBe('medium');
});

it('takes a redirect of a missing page to the start page for a soft 404 too, and a moved page for what it is', function () {
    adfsSite(['/', '/new/'], ['/' => '<a href="/gone/">x</a><a href="old/">y</a>', '/new/' => 'n', '/gone/' => [302, '/'], '/old/' => [301, SITE . '/new/']]);
    $gone = adfsFound($this->project, 'internal_redirect', '/gone/');
    $moved = adfsFound($this->project, 'internal_redirect', '/old/');

    LinkTracer::run($this->project, 10);

    expect($gone->refresh()->code)->toBe('soft_404')
        ->and($moved->refresh()->code)->toBe('internal_redirect')
        ->and($moved->detail('correct'))->toBe(SITE . '/new/')
        ->and($moved->detail('sources'))->toBe([['url' => SITE . '/', 'id' => 1]]);
});

it('leaves a redirect somebody chose for a missing page as it is', function () {
    $seo = new AdfsFakeSeo();
    $seo->redirect('gone', SITE . '/', 301, 'all');
    SSeo::fake($seo);
    adfsSite(['/'], ['/' => '<a href="/gone/">x</a>', '/gone/' => [301, '/']]);
    $issue = adfsFound($this->project, 'internal_redirect', '/gone/');

    LinkTracer::run($this->project, 10);

    expect($issue->refresh()->code)->toBe('internal_redirect')->and($issue->detail('correct'))->toBe(SITE . '/');
});

it('gives the page as a visitor gets it', function () {
    adfsSite(['/'], ['/a' => [301, '/a/'], '/a/' => '<h1>A</h1>']);

    expect(LinkTracer::html($this->project, SITE . '/a'))->toBe('<h1>A</h1>')->and(LinkTracer::html($this->project, SITE . '/none'))->toBeNull();
});

it('believes the site of today when the address no longer redirects', function () {
    adfsSite(['/'], ['/' => '<a href="/fixed/">x</a><a href="/lost/">y</a>', '/fixed/' => 'ok']);
    $fixed = adfsFound($this->project, 'internal_redirect', '/fixed/');
    $lost = adfsFound($this->project, 'internal_redirect', '/lost/');

    LinkTracer::run($this->project, 10);

    expect($fixed->refresh()->status)->toBe(Issue::RESOLVED)
        ->and($lost->refresh()->code)->toBe('broken_page')->and($lost->severity)->toBe('high')->and($lost->fix)->toBe('redirect')->and($lost->detail('suggest.new_url'))->toBe(SITE . '/')->and($lost->detail('sources')[0]['id'])->toBe(1);
});

it('keeps what the manager decided about the same soft 404 earlier', function (string $before, string $after) {
    adfsSite(['/'], ['/' => '<a href="/a.pdf">x</a>', '/a.pdf' => [301, '/a.pdf/']]);
    $earlier = adfsFound($this->project, 'soft_404', '/a.pdf', $before);
    adfsFound($this->project, 'internal_redirect', '/a.pdf');

    LinkTracer::run($this->project, 10);

    expect(Issue::query()->count())->toBe(1)->and($earlier->refresh()->status)->toBe($after);
})->with([[Issue::IGNORED, Issue::IGNORED], [Issue::RESOLVED, Issue::OPEN]]);

it('shows a closing slash redirect only with the page that links to the other form', function () {
    adfsSite(['/', '/refund/', '/terms/', '/buy/'], [
        '/' => '<a href="/refund/">right</a>', '/refund/' => 'r', '/terms/' => 't', '/buy/' => '<a href="/refund#top">wrong</a>',
    ]);
    $linked = adfsFound($this->project, 'slash_redirect', '/refund');
    $unlinked = adfsFound($this->project, 'slash_redirect', '/terms');

    expect(Cards::for($this->project))->toBe([]);

    LinkTracer::run($this->project, 10);
    $cards = Cards::for($this->project);

    expect($linked->refresh()->detail('sources'))->toBe([['url' => SITE . '/buy/', 'id' => 4]])
        ->and($linked->detail('correct'))->toBe(SITE . '/refund/')
        ->and($unlinked->refresh()->status)->toBe(Issue::RESOLVED)
        ->and($cards)->toHaveCount(1)->and($cards[0]['count'])->toBe(1)
        ->and($cards[0]['items'][0]['details']['sources'][0]['id'])->toBe(4);
});

it('does not take a right link for one with the wrong protocol or www', function () {
    adfsSite(['/', '/a/', '/b/'], ['/' => '<a href="/a/">right</a>', '/a/' => 'a', '/b/' => '<a href="http://example.test/a/">wrong</a>']);
    $issue = Issue::query()->create(['project_id' => $this->project->id, 'source' => 'audit', 'code' => 'host_redirect', 'severity' => 'low', 'url' => 'http://example.test/a/',
        'url_hash' => sha1('http://example.test/a/'), 'fix' => 'manual', 'details' => [], 'status' => Issue::OPEN]);

    LinkTracer::run($this->project, 10);

    expect($issue->refresh()->detail('sources'))->toBe([['url' => SITE . '/b/', 'id' => 3]]);
});

it('goes on from where it stopped, on the next tick, and then stops asking', function () {
    $asked = adfsSite(['/', '/a/', '/b/'], ['/' => 'x', '/a/' => 'x', '/b/' => '<a href="/missing/">x</a>']);
    $issue = adfsFound($this->project, 'broken_page', '/missing/');

    LinkTracer::run($this->project, 0);
    expect($asked)->toHaveCount(0)->and($issue->refresh()->detail('traced'))->toBeNull()->and($issue->detail('tries'))->toBeNull();

    (new Jobs())->tick();
    expect($issue->refresh()->detail('sources'))->toBe([['url' => SITE . '/b/', 'id' => 3]]);

    $count = count($asked);
    (new Jobs())->tick();
    expect($asked)->toHaveCount($count);
});

it('resolves nothing and gives up after a few tries when the site does not answer its own server', function (?array $answer) {
    adfsSite(['/', '/a/', '/b/', '/c/', '/d/'], []);
    $asked = 0;
    LinkTracer::useFetcher(static function () use (&$asked, $answer) {
        $asked++;

        return $answer;
    });
    $issue = adfsFound($this->project, 'slash_redirect', '/a');
    LinkTracer::run($this->project, 10);
    expect($asked)->toBe(3);

    foreach (range(1, 6) as $i) {
        LinkTracer::run($this->project, 10);
    }

    expect($asked)->toBe(15)->and($issue->refresh()->status)->toBe(Issue::OPEN)->and($issue->detail('traced'))->toBeTrue()->and($issue->detail('sources'))->toBeNull();
})->with(['no answer' => [null], 'a firewall' => [['status' => 403, 'location' => '', 'body' => 'Just a moment...']]]);

it('asks no host but the site’s own', function () {
    $asked = adfsSite(['/'], ['/' => '<a href="/out/">x</a>', '/out/' => [302, 'http://169.254.169.254/latest/']]);
    $issue = adfsFound($this->project, 'internal_redirect', '/out/');

    LinkTracer::run($this->project, 10);

    expect((array) $asked)->toBe([SITE . '/out/', SITE . '/'])->and($issue->refresh()->code)->toBe('internal_redirect');
});

it('reads only web links out of a page', function () {
    $links = LinkTracer::links('<base href="/shop/"><a href="a/?x=1&amp;y=2">a</a><a href="javascript:alert(1)">j</a><a href=mailto:x\y.z>m</a><a href="#top">t</a><img src="//www.example.test/i.png">', SITE . '/b/');

    expect(array_keys($links))->toContain('example.test/shop/a/?x=1&y=2', 'example.test/i.png')->and(implode(' ', array_keys($links)))->not->toContain('javascript')->not->toContain('mailto');
});
