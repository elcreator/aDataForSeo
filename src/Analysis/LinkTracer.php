<?php

namespace Elcreator\aDataForSeo\Analysis;

use Elcreator\aDataForSeo\Integrations\SSeo;
use Elcreator\aDataForSeo\Models\Issue;
use Elcreator\aDataForSeo\Models\Project;
use Elcreator\aDataForSeo\Support\EventLog;
use Elcreator\aDataForSeo\Support\UrlMap;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a crawl leaves open about an address that redirects or is missing: where it ends, and on
 * which page the link to it stands. A redirect that ends in "not found" (the CMS adds the closing
 * slash to a missing file first) is a missing page for the visitor, so it is reported as one.
 *
 * Free: it reads the site's own pages, a few seconds at a time, after an audit and then on every
 * tick until each address has its source or all pages were read. Only the project's own host is
 * ever asked, redirects included. Progress is kept in the finding's `details`:
 * `end` {status, url}, `correct` (the address to link to), `sources` [{url, id}], `read_to` (last
 * document read), `traced`.
 */
final class LinkTracer
{
    /** Redirects the CMS and sSeo make on purpose: worth a word only for a page that links to the other form. */
    public const BY_SETTING = ['slash_redirect', 'host_redirect'];

    private const CODES = ['internal_redirect', 'soft_404', 'broken_page', ...self::BY_SETTING];

    private const PER_RUN = 200;
    private const TRIES = 5;
    private const SOURCES = 5;
    private const HOPS = 5;
    private const MAX_BYTES = 3_000_000;

    /** @var (\Closure(string): ?array{status: int, location: string, body: string})|null */
    private static ?\Closure $fetcher = null;

    /** @var array<string, array{status: int, location: string, body: string}|null> */
    private array $read = [];

    /** @var array<int, true> documents already looked through in this run */
    private array $looked = [];

    private float $deadline;

    private bool $answered = false;

    private function __construct(private readonly Project $project, private readonly UrlMap $map, float $seconds)
    {
        $this->deadline = microtime(true) + $seconds;
    }

    /** Test seam: answers instead of the site. */
    public static function useFetcher(?\Closure $fetcher): void
    {
        self::$fetcher = $fetcher;
    }

    /** An extra on top of a paid audit: its own failure must not fail anything else. */
    public static function run(Project $project, float $seconds): void
    {
        try {
            self::trace($project, $seconds);
        } catch (Throwable $e) {
            EventLog::write('Links not traced: ' . $e->getMessage());
        }
    }

    /** The page as a visitor gets it, redirects followed; null when the site does not answer its own server. */
    public static function html(Project $project, string $url, float $seconds = 5): ?string
    {
        $tracer = new self($project, UrlMap::for($project), $seconds);
        $end = $tracer->end($url);

        return $end !== null && $end['status'] === 200 ? ($tracer->read[$end['url']]['body'] ?? null) : null;
    }

    private static function trace(Project $project, float $seconds): void
    {
        $host = $project->host();
        $open = Issue::query()->where('project_id', $project->getKey())->where('status', Issue::OPEN)->whereIn('code', self::CODES)->orderBy('id')->get()
            ->filter(static fn (Issue $i) => !$i->detail('traced') && UrlMap::sameHost((string) $i->url, $host))->take(self::PER_RUN);

        if ($open->isEmpty()) {
            return;
        }

        $tracer = new self($project, UrlMap::for($project), $seconds);
        $wanted = [];

        foreach ($open as $issue) {
            $issue = $tracer->follow($issue);

            if ($issue !== null) {
                $wanted[] = $issue;
            }
        }

        $tracer->findSources($wanted);
    }

    /** Where the address ends. Null when nothing more can be learnt about it now. */
    private function follow(Issue $issue): ?Issue
    {
        if (in_array($issue->code, self::BY_SETTING, true) && $issue->detail('correct') === null) {
            $own = (string) ($this->map->resolve((string) strtok((string) $issue->url, '?#'))['url'] ?? '');
            $query = (string) parse_url((string) $issue->url, PHP_URL_QUERY);
            self::note($issue, ['correct' => $own === '' ? '' : $own . ($query === '' ? '' : '?' . $query)]);
        }

        if ($issue->code !== 'internal_redirect' || $issue->detail('end') !== null) {
            return $issue;
        }

        if (microtime(true) >= $this->deadline) {
            return null;
        }

        $end = $this->end((string) $issue->url);

        if ($end === null) {
            self::failed($issue);

            return null;
        }

        // Google treats a redirect of a missing page to the start page as "not found" too.
        $missing = in_array($end['status'], [404, 410], true)
            || ($end['status'] === 200 && UrlMap::normalise($end['url']) === '/' && UrlMap::normalise((string) $issue->url) !== '/' && !$this->redirectedByHand((string) $issue->url));

        // No redirect any more: fixed since the audit, or plainly "not found".
        if ($end['url'] === (string) $issue->url) {
            self::note($issue, ['end' => $end]);

            if ($missing) {
                self::note($issue, ['suggest' => ['new_url' => Audit::nearestParent((string) $issue->url, $this->map, UrlMap::siteUrl($this->project))]]);

                return self::asMissing($issue, 'broken_page', 'high', 'redirect');
            }

            $issue->forceFill(['status' => Issue::RESOLVED])->save();

            return null;
        }

        self::note($issue, ['end' => $end] + ($missing ? [] : ['correct' => $end['url']]));

        return $missing ? self::asMissing($issue, 'soft_404', 'medium') : $issue;
    }

    /** In sSeo's redirect table, this plugin's own fix for a missing page included: somebody chose the target. */
    private function redirectedByHand(string $url): bool
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');

        return SSeo::available() && (SSeo::redirectExists($path, 'all') || SSeo::redirectExists($path, (string) $this->project->domain_key));
    }

    /** @return array{status: int, url: string}|null */
    private function end(string $url): ?array
    {
        for ($hop = 0; $hop <= self::HOPS; $hop++) {
            $answer = $this->get($url);

            if ($answer === null || $answer['status'] === 0) {
                return null;
            }

            if ($answer['status'] < 300 || $answer['status'] >= 400 || $answer['location'] === '') {
                return ['status' => $answer['status'], 'url' => $url];
            }

            $next = self::absolute($answer['location'], $url);

            if (!UrlMap::sameHost($next, $this->project->host())) {
                return ['status' => $answer['status'], 'url' => $next];
            }

            $url = $next;
        }

        return null;
    }

    /** The finding under its real name; an earlier one for the same address is taken up again. */
    private static function asMissing(Issue $issue, string $code, string $severity, string $fix = 'manual'): Issue
    {
        $earlier = Issue::query()->where('project_id', $issue->project_id)->where('code', $code)->where('url_hash', $issue->url_hash)->first();

        if ($earlier !== null) {
            $details = $issue->details;
            $job = $issue->job_id;
            $issue->delete();
            $earlier->forceFill(['job_id' => $job, 'details' => $details] + ($earlier->status === Issue::RESOLVED ? ['status' => Issue::OPEN] : []))->save();

            return $earlier;
        }

        $issue->forceFill(['code' => $code, 'severity' => $severity, 'fix' => $fix])->save();

        return $issue;
    }

    /** @param Issue[] $issues */
    private function findSources(array $issues): void
    {
        $sources = [];
        $readTo = [];

        foreach ($issues as $issue) {
            $sources[$issue->id] = $this->known((string) $issue->url);
            $readTo[$issue->id] = (int) $issue->detail('read_to', 0);
        }

        $pages = [];

        foreach ($this->map->urls() as $entry) {
            $pages[$entry['id']] ??= $entry['url'];
        }

        ksort($pages);

        // The likely pages first: the one named like the file, those with the address in their text, the start page.
        foreach ($issues as $issue) {
            foreach ($readTo[$issue->id] === 0 ? $this->likely((string) $issue->url, $pages, in_array($issue->code, self::BY_SETTING, true)) : [] as $id) {
                if ($sources[$issue->id] !== [] || $this->stopped()) {
                    break;
                }

                $this->look($id, $pages[$id], $issues, $sources);
            }
        }

        $left = array_filter($issues, static fn (Issue $i) => $sources[$i->id] === []);

        foreach ($pages as $id => $url) {
            if ($left === [] || $this->stopped()) {
                break;
            }

            $due = array_filter($left, static fn (Issue $i) => $readTo[$i->id] < $id);

            if ($due === []) {
                continue;
            }

            $this->look($id, $url, $due, $sources);

            foreach ($due as $issue) {
                $readTo[$issue->id] = $id;
            }

            $left = array_filter($left, static fn (Issue $i) => $sources[$i->id] === []);
        }

        $last = array_key_last($pages) ?? 0;

        foreach ($issues as $issue) {
            $found = $sources[$issue->id];

            // A site that does not answer this server says nothing about its links.
            if ($found === [] && !$this->answered) {
                // Out of time before the first page was asked is not a failure.
                if ($this->read !== []) {
                    self::failed($issue);
                }

                continue;
            }

            $traced = $found !== [] || $readTo[$issue->id] >= $last;
            self::note($issue, ['sources' => $found, 'read_to' => $readTo[$issue->id]] + ($traced ? ['traced' => true] : []));

            if ($traced && $found === [] && in_array($issue->code, self::BY_SETTING, true)) {
                $issue->forceFill(['status' => Issue::RESOLVED])->save();
            }
        }
    }

    /** Out of time, or three pages in a row did not answer and none did before. */
    private function stopped(): bool
    {
        return microtime(true) >= $this->deadline || (!$this->answered && count($this->read) >= 3);
    }

    private static function failed(Issue $issue): void
    {
        $tries = (int) $issue->detail('tries', 0) + 1;
        self::note($issue, ['tries' => $tries] + ($tries >= self::TRIES ? ['traced' => true] : []));
    }

    /** Pages the audit itself named as holding a link to the address. */
    private function known(string $url): array
    {
        $links = Issue::query()->where('project_id', $this->project->getKey())->where('code', 'broken_link')->where('status', Issue::OPEN)
            ->where('url', 'like', '% → ' . addcslashes($url, '%_\\'))->limit(self::SOURCES)->get();

        return $links->map(fn (Issue $i) => ['url' => (string) $i->detail('from', ''), 'id' => $i->document_id ?? $this->map->documentOf((string) $i->url)])
            ->filter(static fn (array $s) => $s['url'] !== '')->values()->all();
    }

    /**
     * @param array<int, string> $pages
     * @return int[]
     */
    private function likely(string $url, array $pages, bool $startOnly): array
    {
        $start = (int) array_search('/', array_map(UrlMap::normalise(...), $pages), true);

        if ($startOnly) {
            return isset($pages[$start]) ? [$start] : [];
        }

        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $names = array_filter(array_map(static fn ($s) => mb_strtolower((string) preg_replace('/\.\w+$/', '', $s)), explode('/', $path)), static fn ($s) => mb_strlen($s) > 2);
        $ids = [];

        foreach ($pages as $id => $page) {
            $segments = explode('/', trim(UrlMap::normalise($page), '/'));

            if (in_array(end($segments), $names, true)) {
                $ids[] = $id;
            }
        }

        try {
            $like = '%' . addcslashes(ltrim($path, '/'), '%_\\') . '%';
            $text = DB::table('site_content')->where('deleted', 0)->where('content', 'like', $like)->limit(10)->pluck('id')->all();
            $values = DB::getSchemaBuilder()->hasTable('site_tmplvar_contentvalues')
                ? DB::table('site_tmplvar_contentvalues')->where('value', 'like', $like)->limit(10)->pluck('contentid')->all() : [];
            $ids = array_merge($ids, array_map('intval', $text), array_map('intval', $values));
        } catch (Throwable) {
            // The plain reading of all pages finds it as well, only later.
        }

        return array_values(array_unique(array_filter([...$ids, $start], static fn ($id) => isset($pages[$id]))));
    }

    /**
     * @param Issue[] $issues
     * @param array<int, array<int, array{url: string, id: int}>> $sources
     */
    private function look(int $id, string $page, array $issues, array &$sources): void
    {
        if (isset($this->looked[$id])) {
            return;
        }

        $this->looked[$id] = true;
        $answer = $this->get($page);
        // Hundreds of pages may follow: their text is not kept.
        unset($this->read[$page]['body']);

        if ($answer === null || $answer['status'] !== 200 || $answer['body'] === '') {
            return;
        }

        $links = self::links($answer['body'], $page);
        $text = str_replace('\/', '/', $answer['body']);

        foreach ($issues as $issue) {
            $url = (string) $issue->url;
            $path = (string) parse_url($url, PHP_URL_PATH);
            // A file can also be named in a script or a data attribute.
            $named = preg_match('/\.\w{2,5}$/', $path) === 1 && preg_match('#' . preg_quote($path, '#') . '(?![\w./%-])#', $text) === 1;

            if ((isset($links[$issue->code === 'host_redirect' ? self::exactKey($url) : self::key($url)]) || $named) && count($sources[$issue->id]) < self::SOURCES && !in_array($id, array_column($sources[$issue->id], 'id'), true)) {
                $sources[$issue->id][] = ['url' => $page, 'id' => $id];
            }
        }
    }

    /** @return array<string, true> the addresses a page links to */
    public static function links(string $html, string $page): array
    {
        $base = preg_match('/<base\b[^>]*\bhref\s*=\s*["\']?([^"\'\s>]+)/i', $html, $m) ? self::absolute(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), $page) : $page;
        preg_match_all('/\b(?:href|src)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $html, $found, PREG_SET_ORDER);
        $links = [];

        foreach ($found as $match) {
            $link = trim(html_entity_decode((string) end($match), ENT_QUOTES | ENT_HTML5));

            if ($link !== '' && $link[0] !== '#' && (!preg_match('/^[a-z][a-z0-9+.-]*:/i', $link) || preg_match('#^https?://#i', $link))) {
                $link = self::absolute($link, $base);
                $links[self::key($link)] = $links[self::exactKey($link)] = true;
            }
        }

        return $links;
    }

    /** One spelling for addresses that differ by protocol, www, encoding or fragment; the closing slash matters. */
    private static function key(string $url): string
    {
        $parts = parse_url($url) ?: [];

        return preg_replace('/^www\./', '', strtolower((string) ($parts['host'] ?? ''))) . rawurldecode((string) ($parts['path'] ?? '/')) . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** The same with protocol and www, for a finding that is about nothing else. */
    private static function exactKey(string $url): string
    {
        $parts = parse_url($url) ?: [];

        return strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '')) . self::key($url);
    }

    private static function absolute(string $link, string $base): string
    {
        if (preg_match('#^https?://#i', $link)) {
            return $link;
        }

        $parts = parse_url($base) ?: [];
        $scheme = (string) ($parts['scheme'] ?? 'https');

        if (str_starts_with($link, '//')) {
            return $scheme . ':' . $link;
        }

        $root = $scheme . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = (string) ($parts['path'] ?? '/');

        if (str_starts_with($link, '/')) {
            return $root . $link;
        }

        return $root . (str_starts_with($link, '?') ? $path . $link : substr($path, 0, (int) strrpos($path, '/') + 1) . preg_replace('#^(\./)+#', '', $link));
    }

    /** @return array{status: int, location: string, body: string}|null */
    private function get(string $url): ?array
    {
        if (array_key_exists($url, $this->read)) {
            return $this->read[$url];
        }

        if (!preg_match('#^https?://#i', $url) || !UrlMap::sameHost($url, $this->project->host())) {
            return null;
        }

        $answer = self::$fetcher !== null ? (self::$fetcher)($url) : self::fetch($url, max(1, (int) ceil($this->deadline - microtime(true))));

        // A firewall's refusal or an outage says nothing about the page or its links.
        if ($answer !== null && (in_array($answer['status'], [0, 401, 403, 429], true) || $answer['status'] >= 500)) {
            $answer = null;
        }

        $this->answered = $this->answered || $answer !== null;

        return $this->read[$url] = $answer;
    }

    /** @return array{status: int, location: string, body: string}|null */
    private static function fetch(string $url, int $seconds): ?array
    {
        $body = '';
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => min(10, $seconds),
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; aDataForSeo link check)',
            CURLOPT_HTTPHEADER => ['Accept: text/html,*/*;q=0.8', 'Accept-Language: *'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                $body .= $chunk;

                return strlen($body) > self::MAX_BYTES ? 0 : strlen($chunk);
            },
        ]);
        curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $location = (string) curl_getinfo($handle, CURLINFO_REDIRECT_URL);

        return $status === 0 ? null : ['status' => $status, 'location' => $location, 'body' => $body];
    }

    private static function note(Issue $issue, array $details): void
    {
        $issue->forceFill(['details' => $details + (array) $issue->details])->save();
    }
}
