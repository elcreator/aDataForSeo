<?php

namespace Elcreator\aDataForSeo\Integrations;

use Elcreator\aDataForSeo\Models\Project;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * sLang and sMultisite, asked only when they are installed and switched on.
 *
 * Everything about a domain comes from sMultisite's own table, never from the
 * request: sMultisite switches `site_name`, `site_start` and the rest by the
 * host of the request, so in a worker they are the default site's, and in the
 * manager those of whichever domain the manager was opened on.
 */
final class Sites
{
    public const DEFAULT = 'default';

    private const SLANG = 'Seiger\sLang\Facades\sLang';
    private const MULTISITE = 'Seiger\sMultisite\Models\sMultisite';

    /** Test seam: the sMultisite rows, or null for the real ones. */
    private static ?array $fake = null;

    /** @param array<int, array<string, mixed>>|null $rows */
    public static function fake(?array $rows): void
    {
        self::$fake = $rows;
    }

    public static function hasSLang(): bool
    {
        try {
            return class_exists(self::SLANG) && (bool) evo()->getConfig('check_sLang', false);
        } catch (Throwable) {
            return false;
        }
    }

    public static function hasMultisite(): bool
    {
        if (self::$fake !== null) {
            return true;
        }

        try {
            return class_exists(self::MULTISITE) && (bool) evo()->getConfig('check_sMultisite', false);
        } catch (Throwable) {
            return false;
        }
    }

    /** @return string[] sLang languages, or none */
    public static function languages(): array
    {
        if (!self::hasSLang()) {
            return [];
        }

        try {
            return array_values(array_map('strval', (array) call_user_func([self::SLANG, 'langConfig'])));
        } catch (Throwable) {
            return [];
        }
    }

    /** The language key sSeo stores fields under: the sLang default, or `base`. */
    public static function defaultLanguage(): string
    {
        if (!self::hasSLang()) {
            return 'base';
        }

        try {
            return (string) call_user_func([self::SLANG, 'langDefault']) ?: 'base';
        } catch (Throwable) {
            return 'base';
        }
    }

    /**
     * Every sMultisite site by key, switched-off ones included (their pages are not the default
     * site's either). Empty without sMultisite.
     *
     * @return array<string, array{key: string, domain: string, name: string, resource: int, start: int, active: bool}>
     */
    public static function all(): array
    {
        if (!self::hasMultisite()) {
            return [];
        }

        try {
            $rows = self::$fake ?? call_user_func([self::MULTISITE, 'query'])->orderBy('id')->get()->toArray();
        } catch (Throwable) {
            return [];
        }

        $sites = [];

        foreach ($rows as $row) {
            $key = (string) ($row['key'] ?? '');

            if ($key !== '') {
                $sites[$key] = [
                    'key' => $key,
                    'domain' => self::cleanDomain((string) ($row['domain'] ?? '')),
                    'name' => trim((string) ($row['site_name'] ?? '')),
                    'resource' => (int) ($row['resource'] ?? 0),
                    'start' => (int) ($row['site_start'] ?? 0),
                    'active' => $key === self::DEFAULT || (bool) ($row['active'] ?? false),
                ];
            }
        }

        return $sites;
    }

    /** @return array<string, array{key: string, domain: string, name: string, resource: int, start: int, active: bool}> */
    public static function active(): array
    {
        return array_filter(self::all(), static fn (array $site) => $site['active']);
    }

    /** @return array{key: string, domain: string, name: string, resource: int, start: int, active: bool}|null */
    public static function site(string $key): ?array
    {
        return self::active()[$key] ?? null;
    }

    /** The key of a site named by its key or its domain; '' is the default one. Null when there is no such active site. */
    public static function keyOf(string $site): ?string
    {
        $site = trim($site);

        if ($site === '' || $site === self::DEFAULT) {
            return self::DEFAULT;
        }

        $active = self::active();

        if (isset($active[$site])) {
            return $site;
        }

        $domain = self::cleanDomain($site);

        foreach ($active as $key => $row) {
            if ($row['domain'] !== '' && $row['domain'] === $domain) {
                return $key;
            }
        }

        return null;
    }

    /** The site a document belongs to, by the same rule sSeo stores its fields under. */
    public static function domainKey(int $documentId): string
    {
        $sites = self::active();

        if (count($sites) < 2) {
            return self::DEFAULT;
        }

        $parents = [];
        $id = $documentId;

        try {
            while ($id > 0 && !isset($parents[$id]) && count($parents) < 50) {
                $parents[$id] = (int) DB::table('site_content')->where('id', $id)->value('parent');
                $id = $parents[$id];
            }
        } catch (Throwable) {
            return self::DEFAULT;
        }

        return self::keyIn($documentId, $parents, $sites);
    }

    /**
     * The same for a tree already in memory.
     *
     * @param array<int, int> $parents document id => parent id
     * @param array<string, array{key: string, resource: int, start: int}> $sites
     */
    public static function keyIn(int $documentId, array $parents, array $sites): string
    {
        foreach ($sites as $key => $site) {
            if ($site['start'] === $documentId) {
                return (string) $key;
            }
        }

        $roots = [];

        foreach ($sites as $key => $site) {
            if ($site['resource'] > 0) {
                $roots[$site['resource']] = (string) $key;
            }
        }

        for ($id = $documentId, $guard = 0; $id > 0 && $guard < 50; $id = $parents[$id] ?? 0, $guard++) {
            if (isset($roots[$id])) {
                return $roots[$id];
            }
        }

        return self::DEFAULT;
    }

    /** @return string[] bare hosts (no www, no port) of the other sites of this installation */
    public static function otherHosts(Project $project): array
    {
        $hosts = [];

        foreach (self::active() as $key => $site) {
            $host = (string) preg_replace(['/:\d+$/', '/^www\./'], '', $site['domain']);

            if ($key !== $project->domain_key && $host !== '' && $host !== $project->host()) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    private static function cleanDomain(string $domain): string
    {
        return (string) preg_replace(['#^[a-z]+://#', '#/.*$#'], '', strtolower(trim($domain)));
    }
}
