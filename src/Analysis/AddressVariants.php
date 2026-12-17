<?php

namespace Elcreator\aDataForSeo\Analysis;

use Elcreator\aDataForSeo\Integrations\SSeo;

/**
 * The same page under another address: a further page of a list (`?page=2`) or tracking
 * parameters (`?utm_source=…`).
 *
 * Google expects the pages of a list to share their title and description, and folds tracking
 * parameters into the page itself, so a crawl that reports them apart reports nothing to fix.
 */
final class AddressVariants
{
    private const TRACKING = '/^(utm_\w+|gclid|gbraid|wbraid|fbclid|msclkid|yclid|_ga|mc_cid|mc_eid|srsltid)$/i';

    /** `page`, and DocLister's `<id>_page`; only with a number, so a `page=contacts` stays a page of its own. */
    private const PAGING = '/^(\w+_)?(page|paged|start|offset)$/i';

    /** Findings about the page's own fields: a variant repeats what is wrong with the page itself. */
    private const REPEATED = ['empty_title', 'title_too_long', 'title_too_short', 'empty_description', 'no_h1', 'no_canonical'];

    private const SHARED = ['duplicate_title', 'duplicate_description'];

    /**
     * Cloudflare's own addresses: `/cdn-cgi/l/email-protection` is how it hides an email from
     * robots. A crawler gets a 404 there, a visitor the email. Also as the target of "from → to".
     */
    private const SERVICE = '#(^|→ )https?://[^/]+/cdn-cgi/#iu';

    /** The address without its paging and tracking parameters. */
    public static function clean(string $url): string
    {
        [$address, $query] = explode('?', explode('#', $url, 2)[0], 2) + [1 => ''];
        $paging = SSeo::paginationParameter();
        $kept = array_filter(explode('&', $query), static function (string $pair) use ($paging): bool {
            [$name, $value] = array_map('rawurldecode', explode('=', $pair, 2) + [1 => '']);

            return $pair !== '' && !preg_match(self::TRACKING, $name) && !(($name === $paging || preg_match(self::PAGING, $name)) && ctype_digit($value));
        });

        return $address . ($kept === [] ? '' : '?' . implode('&', $kept));
    }

    /**
     * The findings without those about a service address and those that only repeat another one on
     * a variant of its address. Pages share a title or description only when at least two different pages are left in the group.
     *
     * @param array<int, array<string, mixed>> $issues
     * @return array<int, array<string, mixed>>
     */
    public static function withoutRepeats(array $issues): array
    {
        $found = [];
        $shown = [];
        $seen = [];
        $issues = array_values(array_filter($issues, static fn (array $issue) => !preg_match(self::SERVICE, (string) ($issue['url'] ?? ''))));

        foreach ($issues as $issue) {
            $found[$issue['code']][(string) ($issue['url'] ?? '')] = true;
        }

        foreach ($issues as $issue) {
            if (in_array($issue['code'], self::SHARED, true)) {
                $url = (string) $issue['url'];
                $clean = self::clean($url);
                $group = $issue['code'] . '|' . ($issue['details']['group'] ?? '');

                $seen[$group] = ($seen[$group] ?? 0) + 1;

                // The page's own address stands for the page; without it, the first variant seen.
                if (!isset($shown[$group][$clean]) || $url === $clean) {
                    $shown[$group][$clean] = $url;
                }
            }
        }

        $kept = [];

        foreach ($issues as $issue) {
            $url = (string) ($issue['url'] ?? '');
            $clean = self::clean($url);

            if (in_array($issue['code'], self::SHARED, true)) {
                $group = $issue['code'] . '|' . ($issue['details']['group'] ?? '');
                $pages = $shown[$group];

                if ($pages[$clean] !== $url) {
                    continue;
                }

                // An answer cut short names fewer pages than the group has: the others may well be different pages.
                if ($seen[$group] < (int) ($issue['details']['pages'] ?? 0)) {
                    $kept[] = $issue;

                    continue;
                }

                if (count($pages) < 2) {
                    continue;
                }

                $issue['details']['pages'] = count($pages);
            } elseif ($clean !== $url && in_array($issue['code'], self::REPEATED, true) && isset($found[$issue['code']][$clean])) {
                continue;
            }

            $kept[] = $issue;
        }

        return $kept;
    }
}
