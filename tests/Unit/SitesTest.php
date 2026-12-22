<?php

use Elcreator\aDataForSeo\Analysis\Serp;
use Elcreator\aDataForSeo\Fixes\DraftDocument;
use Elcreator\aDataForSeo\Http\Controllers\BootstrapController;
use Elcreator\aDataForSeo\Http\Controllers\SettingsController;
use Elcreator\aDataForSeo\Integrations\Sites;
use Elcreator\aDataForSeo\Integrations\SSeo;
use Elcreator\aDataForSeo\Listeners\DashboardWidget;
use Elcreator\aDataForSeo\Mcp\Operations;
use Elcreator\aDataForSeo\Models\Issue;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Project;
use Elcreator\aDataForSeo\Models\Target;
use Elcreator\aDataForSeo\Services\Actor;
use Elcreator\aDataForSeo\Services\Fixes;
use Elcreator\aDataForSeo\Services\Jobs;
use Elcreator\aDataForSeo\Services\Projects;
use Elcreator\aDataForSeo\Services\WorkbenchException;
use Elcreator\aDataForSeo\Services\Writer;
use Elcreator\aDataForSeo\Support\Principal;
use Elcreator\aDataForSeo\Support\UrlMap;
use Illuminate\Http\Request;

/**
 * sMultisite: one installation, several domains. The main site (example.test), a shop on its
 * own domain under a container document, and a switched-off one.
 */
beforeEach(function () {
    adfsReset();
    AdfsTestCore::$config += ['friendly_urls' => 1, 'use_alias_path' => 1, 'friendly_url_suffix' => '/'];

    $this->home = adfsDocument('home');
    $this->contacts = adfsDocument('kontakty');
    $this->shop = adfsDocument('shop-root', ['alias_visible' => 0]);
    $this->shopHome = adfsDocument('shop-home', ['parent' => $this->shop]);
    $this->shopContacts = adfsDocument('shop-kontakty', ['parent' => $this->shop]);
    $this->off = adfsDocument('off-root');
    $this->offPage = adfsDocument('off-page', ['parent' => $this->off]);
    AdfsTestCore::$config['site_start'] = $this->home;

    $this->rows = [
        ['key' => 'default', 'domain' => 'example.test', 'site_name' => 'Example Realty', 'resource' => 0, 'site_start' => $this->home, 'active' => 1],
        ['key' => 'shop', 'domain' => 'https://Shop.example.pl/', 'site_name' => 'The Shop', 'resource' => $this->shop, 'site_start' => $this->shopHome, 'active' => 1],
        ['key' => 'off', 'domain' => 'off.example.test', 'site_name' => 'Off', 'resource' => $this->off, 'site_start' => $this->offPage, 'active' => 0],
    ];
    Sites::fake($this->rows);
    $this->main = adfsProject(['billing' => 'gateway', 'monthly_cap' => 3.0]);
});

function adfsSitesRequest(string $site): void
{
    AdfsTestCore::$request = Request::create('/bootstrap?site=' . rawurlencode($site));
}

it('creates a project per domain with its own market and the way the main site pays', function () {
    $shop = Projects::current('shop');

    expect($shop->domain)->toBe('shop.example.pl')
        ->and($shop->domain_key)->toBe('shop')
        ->and($shop->primaryMarket()['country'])->toBe('PL')
        ->and($shop->siteLanguages())->toBe(['pl'])
        ->and($shop->billing)->toBe('gateway')
        ->and($shop->mode)->toBe('pro')
        ->and($shop->monthly_cap)->toBe(3.0)
        ->and($shop->schedule)->toBe([])
        ->and(Projects::current('shop.example.pl')->id)->toBe($shop->id)
        ->and(Projects::current()->id)->toBe($this->main->id);

    // Renamed in sMultisite: the project follows.
    $this->rows[1]['domain'] = 'obchod.example.cz';
    Sites::fake($this->rows);
    expect(Projects::current('shop')->domain)->toBe('obchod.example.cz');
});

it('looks at a site without saving its project, its new domain or the main project', function () {
    $draft = Projects::peek('shop');
    expect($draft->exists)->toBeFalse()
        ->and($draft->only(['domain', 'billing', 'monthly_cap']))->toBe(['domain' => 'shop.example.pl', 'billing' => 'gateway', 'monthly_cap' => 3.0])
        ->and(Project::query()->count())->toBe(1);

    Projects::current('shop');
    $this->rows[1]['domain'] = 'obchod.example.cz';
    Sites::fake($this->rows);
    expect(Projects::peek('shop')->domain)->toBe('obchod.example.cz')
        ->and(Project::query()->where('domain_key', 'shop')->value('domain'))->toBe('shop.example.pl');

    Project::query()->delete();
    Projects::peek('shop');
    expect(Project::query()->count())->toBe(0);

    Projects::current('shop');
    expect(Project::query()->orderBy('id')->pluck('domain_key')->all())->toBe(['default', 'shop']);
});

it('refuses a site that is not there or is switched off, and creates nothing', function (string $site) {
    expect(fn () => Projects::current($site))->toThrow(WorkbenchException::class)
        ->and(Project::query()->count())->toBe(1);
})->with(['off', 'nowhere', 'off.example.test']);

it('gives each domain only its own pages, its own start page and no container', function () {
    $urls = static fn (Project $p) => array_column(UrlMap::for($p)->urls(), 'url', 'id');

    expect($urls($this->main))->toBe([$this->home => 'https://example.test/', $this->contacts => 'https://example.test/kontakty'])
        ->and($urls(Projects::current('shop')))->toBe([$this->shopHome => 'https://shop.example.pl/', $this->shopContacts => 'https://shop.example.pl/shop-kontakty']);

    // The same from a worker that has no alias cache: the hidden container is not in the address.
    AdfsTestCore::$staleAliases = true;
    UrlMap::invalidate();
    expect($urls(Projects::current('shop'))[$this->shopContacts])->toBe('https://shop.example.pl/shop-kontakty/');
});

it('keeps one map of every page without sMultisite', function () {
    Sites::fake(null);

    expect(array_column(UrlMap::for($this->main)->urls(), 'id'))->toContain($this->contacts, $this->shopContacts, $this->offPage);
});

it('finds the site of a document and leaves the pages of a switched-off one to the main site', function () {
    expect(Sites::domainKey($this->contacts))->toBe('default')
        ->and(Sites::domainKey($this->shopContacts))->toBe('shop')
        ->and(Sites::domainKey($this->shop))->toBe('shop')
        ->and(Sites::domainKey($this->offPage))->toBe('default')
        ->and(Projects::forDocument($this->shopContacts))->toBeNull()
        ->and(Projects::forDocument($this->contacts)->id)->toBe($this->main->id);
});

it('does not take a site on a subdomain for the main one', function () {
    $this->rows[1]['domain'] = 'shop.example.test';
    Sites::fake($this->rows);
    $others = Sites::otherHosts($this->main);

    expect($others)->toBe(['shop.example.test'])
        ->and(Serp::ofProject('shop.example.test', 'example.test', $others))->toBeFalse()
        ->and(Serp::ofProject('blog.example.test', 'example.test', $others))->toBeTrue()
        ->and(Serp::ofProject('shop.example.test', 'shop.example.test', ['example.test']))->toBeTrue()
        ->and(Serp::ofProject('example.test', 'shop.example.test', ['example.test']))->toBeFalse()
        ->and(Serp::ofOwner('example.test', 'shop.example.test', ['example.test']))->toBeTrue()
        ->and(Serp::ofOwner('rival.example', 'shop.example.test', ['example.test']))->toBeFalse();
});

it('takes the address and the name from the domain, not from the request', function () {
    $shop = Projects::current('shop');

    expect(UrlMap::siteUrl($this->main))->toBe('https://example.test/')
        ->and(UrlMap::siteUrl($shop))->toBe('https://shop.example.pl/')
        ->and(Writer::siteName($shop))->toBe('The Shop')
        ->and(Writer::siteName($this->main))->toBe('Example Realty')
        ->and(Writer::siteName())->toBe('Example Realty');
});

it('writes a redirect for its own domain only', function () {
    adfsAdmin();
    $seo = new AdfsFakeSeo();
    SSeo::fake($seo);
    $fixes = new Fixes(Actor::for(1));
    $issue = static fn (Project $p, string $url) => Issue::query()->create(['project_id' => $p->id, 'source' => 'audit', 'code' => 'broken_page', 'severity' => 'high',
        'url' => $url, 'url_hash' => sha1($url), 'fix' => 'redirect', 'status' => Issue::OPEN]);

    [$change] = $fixes->applyIssue($issue(Projects::current('shop'), 'https://shop.example.pl/gone'), ['new_url' => '/new']);
    expect($seo->redirects[0])->toMatchArray(['old' => 'gone', 'site' => 'shop'])->and($change->domain_key)->toBe('shop');

    Sites::fake(null);
    $fixes->applyIssue($issue($this->main, 'https://example.test/gone-too'), ['new_url' => '/new']);
    expect($seo->redirects[1]['site'])->toBe('all');
});

it('creates a draft inside the container of its site and nowhere else', function () {
    adfsAdmin();
    $shop = Projects::current('shop');
    $target = Target::query()->create(['project_id' => $shop->id, 'country' => 'PL', 'geo' => 'Avalon', 'deal' => 'sale', 'type' => 'house', 'lang' => 'pl',
        'proposed_url' => 'https://shop.example.pl/domy/avalon', 'status' => 'missing']);
    $draft = new DraftDocument();
    $parent = static fn (array $input) => array_column($draft->preview($target, Principal::forUser(1), $input), 'after', 'field')['parent'];

    expect($parent([]))->toBe((string) $this->shop)
        ->and($parent(['parent' => 0]))->toBe((string) $this->shop)
        ->and($parent(['parent' => $this->shopContacts]))->toBe((string) $this->shopContacts)
        ->and(fn () => $parent(['parent' => $this->contacts]))->toThrow(WorkbenchException::class);
});

it('starts no scheduled check for a domain that is switched off', function () {
    adfsAdmin();
    adfsDemoKey();
    $shop = Projects::current('shop');
    $shop->forceFill(['billing' => 'own', 'schedule' => ['coverage' => 7], 'authorized_by' => 1])->save();

    $this->rows[1]['active'] = 0;
    Sites::fake($this->rows);
    expect((new Jobs())->schedules())->toBe(0)->and(Job::query()->count())->toBe(0);

    $this->rows[1]['active'] = 1;
    Sites::fake($this->rows);
    expect((new Jobs())->schedules())->toBe(1)->and(Job::query()->value('project_id'))->toBe($shop->id);
});

it('answers the page for the site it names', function () {
    adfsAdmin();
    AdfsTestCore::$loginUserId = 1;
    $body = static fn () => json_decode((string) (new BootstrapController())->show()->getContent(), true);

    $main = $body();
    expect($main['project']['domain_key'])->toBe('default')
        ->and(array_column($main['sites'], 'domain', 'key'))->toBe(['default' => 'example.test', 'shop' => 'shop.example.pl']);

    adfsSitesRequest('shop');
    expect($body()['project'])->toMatchArray(['domain_key' => 'shop', 'domain' => 'shop.example.pl']);

    adfsSitesRequest('off');
    $refused = (new BootstrapController())->show();
    expect($refused->getStatusCode())->toBe(404)->and(json_decode((string) $refused->getContent(), true)['error'])->toBe('site_unknown');

    Sites::fake(null);
    adfsSitesRequest('');
    expect($body()['sites'])->toBe([]);
});

it('saves the settings of the chosen site and leaves its domain to sMultisite', function () {
    adfsAdmin();
    AdfsTestCore::$loginUserId = 1;
    adfsSitesRequest('shop');

    (new SettingsController())->project(Request::create('/project', 'POST', ['domain' => 'evil.example.com', 'markets' => [['country' => 'PL', 'languages' => ['pl', 'uk']]], 'monthly_cap' => 1]));

    expect(Projects::find('shop'))->domain->toBe('shop.example.pl')->monthly_cap->toBe(1.0)
        ->and(Projects::find('shop')->primaryMarket()['languages'])->toBe(['pl', 'uk'])
        ->and($this->main->refresh()->monthly_cap)->toBe(3.0)
        ->and($this->main->primaryMarket()['country'])->toBe('CZ');
});

it('lets an agent name the site, and a read creates nothing', function () {
    adfsAdmin();
    $actor = Actor::for(1);
    Issue::query()->create(['project_id' => $this->main->id, 'source' => 'audit', 'code' => 'broken_page', 'severity' => 'high', 'url' => 'https://example.test/gone', 'url_hash' => 'g', 'fix' => 'redirect', 'status' => Issue::OPEN]);

    expect(Operations::audit($actor)['cards'])->toHaveCount(1)
        ->and(Operations::audit($actor, ['site' => 'shop.example.pl'])['cards'])->toBe([])
        ->and(Project::query()->count())->toBe(1)
        ->and(fn () => Operations::audit($actor, ['site' => 'nowhere']))->toThrow(WorkbenchException::class);
});

it('lists every served domain in the dashboard widget', function () {
    adfsAdmin();
    AdfsTestCore::$loginUserId = 1;
    Projects::current('shop');
    $body = static fn () => unserialize(DashboardWidget::handle(['widgets' => []]))['adataforseo']['body'];

    expect($body())->toContain('example.test', 'shop.example.pl');

    $this->rows[1]['active'] = 0;
    Sites::fake($this->rows);
    expect($body())->not->toContain('shop.example.pl');
});

it('runs the demo of a further site on its own pages', function () {
    adfsAdmin();
    adfsDemoKey();
    $shop = Projects::current('shop');
    $shop->forceFill(['billing' => 'own'])->save();
    adfsDrive((new Jobs())->start('audit', $shop, ['crawl_pages' => 10], Actor::for(1)));

    $issues = Issue::query()->where('project_id', $shop->id)->get();
    expect($issues)->not->toBeEmpty()
        ->and($issues->pluck('document_id')->filter()->unique()->diff([$this->shopHome, $this->shopContacts])->all())->toBe([])
        ->and($issues->contains(static fn ($i) => str_contains((string) $i->url, '//example.test')))->toBeFalse();
});
