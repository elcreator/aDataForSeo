<?php

namespace Elcreator\aDataForSeo\Engine;

use Elcreator\aDataForSeo\Api\Estimate;
use Elcreator\aDataForSeo\Api\Estimator;
use Elcreator\aDataForSeo\Gateway;
use Elcreator\aDataForSeo\Models\Job;
use Elcreator\aDataForSeo\Models\Step;

/**
 * Turns step definitions into rows and prices them.
 *
 * A definition is `['name', 'kind', 'endpoint', 'payload' => [...]]`. Post and
 * live steps are priced from their tasks; a deferred live step (tasks written
 * later by an analyser) from `estimate_tasks` × `expect_items`; a gateway submit
 * from the gateway's own quote of `payload.op` + `payload.body`; wait, fetch
 * and analyse steps are free. A crawl (`expect_pages`) is priced by the pages the
 * site has; its page limit stays the top of the range, which budgets read. So is
 * the list of a site's pages in Google (`expect_results`).
 */
final class Planner
{
    public static function estimate(array $definition, Estimator|Gateway\Estimator|null $estimator, int $priority = 1): Estimate
    {
        $kind = (string) ($definition['kind'] ?? '');
        $payload = (array) ($definition['payload'] ?? []);

        if (isset($payload['expect_pages'])) {
            return self::crawl($definition, $estimator, $priority);
        }

        if (isset($payload['expect_results'])) {
            return self::results($definition, $estimator);
        }

        if ($kind === 'gw_submit') {
            return $estimator instanceof Gateway\Estimator ? $estimator->quote((string) $payload['op'], (array) $payload['body']) : Estimate::unknown('no_key');
        }

        if (!in_array($kind, ['post', 'live'], true)) {
            return Estimate::free();
        }

        if (!$estimator instanceof Estimator) {
            return Estimate::unknown('no_key');
        }

        $endpoint = (string) ($definition['endpoint'] ?? '');
        $tasks = $payload['tasks'] ?? null;

        if ($tasks === null && !empty($payload['deferred'])) {
            $count = max(0, (int) ($payload['estimate_tasks'] ?? 1));

            if ($count === 0) {
                return Estimate::free();
            }

            $one = $estimator->estimate($endpoint, [['placeholder' => true]], $priority, isset($payload['expect_items']) ? (int) $payload['expect_items'] : null);

            return $one->amount === null ? $one : Estimate::range($one->amount * $count, (float) ($one->low ?? $one->amount) * $count, (float) ($one->high ?? $one->amount) * $count, $one->basis);
        }

        if ($tasks === null) {
            return $estimator->estimate($endpoint, null, $priority);
        }

        $tasks = array_values(array_filter((array) $tasks, 'is_array'));

        // Live steps send one task per request; post steps batch them.
        if ($kind === 'live') {
            return Estimate::sum(array_map(
                static fn ($task) => $estimator->estimate($endpoint, [$task], $priority, isset($payload['expect_items']) ? (int) $payload['expect_items'] : null),
                $tasks
            ));
        }

        return $estimator->estimate($endpoint, $tasks, $priority);
    }

    private static function crawl(array $definition, Estimator|Gateway\Estimator|null $estimator, int $priority): Estimate
    {
        $pages = max(1, (int) $definition['payload']['expect_pages']);
        $limit = self::pageLimit($definition);
        $most = self::estimate(self::withPageLimit($definition, $limit), $estimator, $priority)->ceiling();

        if ($most === null) {
            return Estimate::unknown('pages');
        }

        $expected = $pages < $limit ? self::estimate(self::withPageLimit($definition, $pages), $estimator, $priority)->ceiling() : $most;

        return Estimate::range(min($expected ?? $most, $most), min($expected ?? $most, $most), $most, 'pages');
    }

    /** `site:` results are paid per ten delivered, and each deeper page reads the shallower ones again. */
    private static function results(array $definition, Estimator|Gateway\Estimator|null $estimator): Estimate
    {
        $expected = max(1, (int) $definition['payload']['expect_results']);
        unset($definition['payload']['expect_results']);
        $range = self::estimate($definition, $estimator);

        if ($range->isUnknown()) {
            return $range;
        }

        $pages = max(1, self::pageLimit($definition));
        $most = (float) $range->ceiling();
        $units = 0;

        for ($page = 1; $page <= $pages; $page++) {
            $units += (int) ceil(min($expected, $page * 100) / 10);

            if ($expected < $page * 100) {
                break;
            }
        }

        $amount = min($most, max((float) ($range->low ?? 0), $most * $units / (5 * $pages * ($pages + 1))));

        return Estimate::range($amount, $amount, $most, 'pages');
    }

    /**
     * How much of the site a check will see, for the dialog. Null when the step says nothing about it.
     *
     * @param array<int, array<string, mixed>> $definitions
     * @return array{known: int, limit: int, part: bool, option: string, value: int, all: ?float}|null
     *         `value` of `option` sees everything, for about `all`
     */
    public static function coverageOf(array $definitions, Estimator|Gateway\Estimator|null $estimator, int $priority = 1): ?array
    {
        $size = null;

        foreach ($definitions as $definition) {
            $payload = (array) ($definition['payload'] ?? []);
            $size ??= $payload['size'] ?? null;

            if (isset($payload['expect_pages'])) {
                $known = (int) $payload['expect_pages'];
                $limit = self::pageLimit($definition);

                return ['known' => $known, 'limit' => $limit, 'part' => $known > $limit, 'option' => 'crawl_pages', 'value' => $known,
                    'all' => $known > $limit ? self::estimate(self::withPageLimit($definition, $known), $estimator, $priority)->ceiling() : null];
            }

            if ($size !== null && isset($payload['expect_results'])) {
                $more = $size['enough'] > $size['limit'];
                $definition['payload']['body']['maxPages'] = intdiv($size['enough'], 100);
                $all = $more ? self::estimate($definition, $estimator, $priority)->amount : null;
            }
        }

        return $size === null ? null : ['known' => $size['listed'], 'limit' => $size['limit'], 'part' => $size['listed'] >= $size['limit'], 'option' => 'results', 'value' => $size['enough'], 'all' => $all ?? null];
    }

    public static function pageLimit(array $definition): int
    {
        return (int) ($definition['payload']['body']['maxPages'] ?? $definition['payload']['tasks'][0]['max_crawl_pages'] ?? 0);
    }

    /** The same crawl with another limit, priced by that limit alone. */
    public static function withPageLimit(array $definition, int $pages): array
    {
        unset($definition['payload']['expect_pages']);

        if (isset($definition['payload']['body'])) {
            $definition['payload']['body']['maxPages'] = $pages;
        } else {
            $definition['payload']['tasks'][0]['max_crawl_pages'] = $pages;
        }

        return $definition;
    }

    /** @param array<int, array<string, mixed>> $definitions */
    public static function persist(Job $job, array $definitions, Estimator|Gateway\Estimator|null $estimator, int $startSeq = 1): Estimate
    {
        $estimates = [];
        $seq = $startSeq;
        $priority = (int) $job->option('priority', 1);

        foreach ($definitions as $definition) {
            $estimate = self::estimate($definition, $estimator, $priority);
            $estimates[] = $estimate;

            Step::query()->create([
                'job_id' => $job->getKey(),
                'seq' => $seq++,
                'name' => (string) $definition['name'],
                'kind' => (string) $definition['kind'],
                'endpoint' => (string) ($definition['endpoint'] ?? ''),
                'payload' => (array) ($definition['payload'] ?? []),
                'status' => Step::PENDING,
                'estimate' => $estimate->amount,
            ]);
        }

        return Estimate::sum($estimates);
    }

    /** Insert steps right after `$after`, shifting the rest of the plan. */
    public static function insertAfter(Job $job, Step $after, array $definitions, Estimator|Gateway\Estimator|null $estimator): void
    {
        $definitions = array_values(array_filter($definitions, 'is_array'));

        if ($definitions === []) {
            return;
        }

        $taken = Step::query()->where('job_id', $job->getKey())->pluck('name')->all();

        foreach ($definitions as $i => $definition) {
            $name = (string) $definition['name'];

            while (in_array($name, $taken, true)) {
                $name .= '_';
            }

            $definitions[$i]['name'] = $name;
            $taken[] = $name;
        }

        Step::query()->where('job_id', $job->getKey())->where('seq', '>', $after->seq)->increment('seq', count($definitions));
        self::persist($job, $definitions, $estimator, $after->seq + 1);
    }
}
