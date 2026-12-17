<?php

namespace Elcreator\aDataForSeo\Analysis;

use Elcreator\aDataForSeo\Integrations\SSeo;
use Elcreator\aDataForSeo\Support\UrlMap;
use Illuminate\Support\Facades\DB;

/**
 * Pages the owner keeps out of search: "Searchable" is off on their document (an account, a
 * thank-you page, the site's own search), or sSeo is told not to index their parameter. How such a page would look in Google is not a finding,
 * and opening it must never be offered as a fix. What breaks for a visitor still is one.
 */
final class ClosedPages
{
    private const FOR_VISITORS = ['broken_page', 'soft_404', 'server_error', 'broken_link', 'redirect_loop', 'redirect_chain', 'internal_redirect', 'slash_redirect', 'host_redirect', 'crawl_blocked', 'indexed_not_in_sitemap'];

    /**
     * @param array<int, array<string, mixed>> $issues
     * @return array<int, array<string, mixed>>
     */
    public static function without(array $issues, UrlMap $map): array
    {
        $closed = array_flip(DB::table('site_content')->where('searchable', 0)->where('deleted', 0)->pluck('id')->all());

        $kept = [];
        $dropped = [];

        foreach ($issues as $issue) {
            $url = (string) ($issue['url'] ?? '');

            if (!in_array($issue['code'], self::FOR_VISITORS, true)
                && (SSeo::keepsOut($url) || ($closed !== [] && isset($closed[$issue['document_id'] ?? $map->documentOf($url) ?? 0])))) {
                $group = $issue['code'] . '|' . ($issue['details']['group'] ?? '');
                $dropped[$group] = ($dropped[$group] ?? 0) + 1;

                continue;
            }

            $kept[] = $issue;
        }

        // A group that shares a title counts its pages: the dropped ones are no longer among them.
        foreach ($kept as &$issue) {
            $gone = $dropped[$issue['code'] . '|' . ($issue['details']['group'] ?? '')] ?? 0;

            if ($gone > 0 && isset($issue['details']['group'], $issue['details']['pages'])) {
                $issue['details']['pages'] = max(1, (int) $issue['details']['pages'] - $gone);
            }
        }

        return $kept;
    }
}
