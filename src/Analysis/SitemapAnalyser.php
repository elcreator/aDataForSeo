<?php

namespace Elcreator\aDataForSeo\Analysis;

use Elcreator\aDataForSeo\Engine\Analyser;
use Elcreator\aDataForSeo\Engine\Runtime;
use Elcreator\aDataForSeo\Integrations\Sites;
use Elcreator\aDataForSeo\Integrations\SSeo;
use Elcreator\aDataForSeo\Models\Step;
use Elcreator\aDataForSeo\Support\UrlMap;

/**
 * The pages the site wants indexed: its sitemap (sSeo's streaming reader when
 * installed, else /sitemap.xml), or, without one, its published documents.
 */
final class SitemapAnalyser extends Analyser
{
    public const LIMIT = 5000;

    public function run(Runtime $rt, Step $step): array
    {
        $others = Sites::otherHosts($rt->project);
        $urls = SSeo::sitemapUrls(UrlMap::siteUrl($rt->project), self::LIMIT, (string) $rt->project->domain_key);
        // One sitemap.xml in the site's folder is served on every domain, whichever domain it is about.
        $urls = $others === [] ? $urls : array_filter($urls, static fn ($u) => !in_array(preg_replace('/^www\./', '', strtolower((string) parse_url((string) $u, PHP_URL_HOST))), $others, true));
        $source = 'sitemap';

        if ($urls === []) {
            $urls = array_map(static fn ($e) => $e['url'], UrlMap::for($rt->project)->urls());
            $source = 'documents';
        }

        $urls = array_slice(array_values(array_unique(array_filter($urls, static fn ($u) => is_string($u) && $u !== ''))), 0, self::LIMIT);

        return ['output' => ['source' => $source, 'urls' => $urls, 'count' => count($urls)]];
    }
}
