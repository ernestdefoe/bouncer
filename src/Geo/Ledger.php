<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Geo;

use Carbon\CarbonImmutable;
use ErnestDefoe\Bouncer\Settings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;

/**
 * The map's totals. fold() turns the minute files Recorder wrote into rows
 * (by day, by hour for a week, and bots by day), then deletes them; the
 * admin page reads the rows and prune() drops old ones.
 *
 * The reads use selectRaw only for sum(hits) with GROUP BY, which the query
 * builder has no grouped form of; they name no table, so prefixes don't
 * matter, and they take no input but a bound date.
 */
class Ledger
{
    public const LOCK = 'ernestdefoe-bouncer.map-fold';

    public const CLASSES = ['P', 'H', 'M', 'S', 'A', 'B', 'X', 'Y', 'F', 'D', 'Z'];

    protected const HOUR_DAYS = 7;

    public function __construct(
        protected ConnectionInterface $db,
        protected Storage $storage,
        protected Settings $settings,
        protected Cache $cache,
    ) {
    }

    /** Whether a finished minute is waiting to be folded (the scheduler asks every minute). */
    public function pending(): bool
    {
        return $this->storage->minutes() !== [];
    }

    /** How many finished minutes wait: more than a few means the scheduler isn't running. */
    public function backlog(): int
    {
        return count($this->storage->minutes());
    }

    /**
     * Add up waiting minutes, oldest first.
     *
     * @return int the minutes folded
     */
    public function fold(): int
    {
        $minutes = $this->storage->minutes();

        if ($minutes === [] || ! $this->cache->add(self::LOCK, 1, 120)) {
            return 0;
        }

        $claimed = [];

        try {
            $tally = ['days' => [], 'hours' => [], 'bots' => []];

            foreach ($minutes as $minute) {
                $lines = $this->storage->claim($minute);

                if ($lines !== null) {
                    $claimed[] = $minute;
                    $this->tally($minute, $lines, $tally);
                }
            }

            $this->db->transaction(function () use ($tally) {
                $this->add('bouncer_map_days', 'day', 'class', $tally['days']);
                $this->add('bouncer_map_hours', 'hour', 'class', $tally['hours']);
                $this->add('bouncer_map_bots', 'day', 'bot', $tally['bots']);
            });
        } catch (\Throwable $e) {
            // Nothing was written: put the minutes back for the next run, and say so.
            array_map($this->storage->release(...), $claimed);

            throw $e;
        } finally {
            $this->cache->forget(self::LOCK);
        }

        array_map($this->storage->done(...), $claimed);

        return count($claimed);
    }

    /** Drop rows past their keeping time, and minute files a broken fold left behind. */
    public function prune(): void
    {
        $days = CarbonImmutable::now('UTC')->subDays($this->settings->mapDays())->toDateString();
        $this->db->table('bouncer_map_days')->where('day', '<', $days)->delete();
        $this->db->table('bouncer_map_bots')->where('day', '<', $days)->delete();
        $this->db->table('bouncer_map_hours')
            ->where('hour', '<', CarbonImmutable::now('UTC')->subDays(self::HOUR_DAYS)->format('Y-m-d H:00:00'))
            ->delete();
        $this->storage->prune();
    }

    /**
     * Count one minute's lines into the tally (lines that don't parse are skipped).
     *
     * @param list<string> $lines
     * @param array{days: array<string, array<string, array<string, int>>>, hours: array<string, array<string, array<string, int>>>, bots: array<string, array<string, array<string, int>>>} $tally
     */
    protected function tally(string $minute, array $lines, array &$tally): void
    {
        $day = substr($minute, 0, 4).'-'.substr($minute, 4, 2).'-'.substr($minute, 6, 2);
        $hour = $day.' '.substr($minute, 8, 2).':00:00';

        foreach ($lines as $line) {
            if (! preg_match('/^([A-Z]{2}|--) ([PHMSABXYFDZ])(?: ([A-Za-z0-9._-]{1,48}))?$/', $line, $m)) {
                continue;
            }

            $tally['days'][$day][$m[1]][$m[2]] = ($tally['days'][$day][$m[1]][$m[2]] ?? 0) + 1;
            $tally['hours'][$hour][$m[1]][$m[2]] = ($tally['hours'][$hour][$m[1]][$m[2]] ?? 0) + 1;

            if (isset($m[3])) {
                $tally['bots'][$day][$m[1]][$m[3]] = ($tally['bots'][$day][$m[1]][$m[3]] ?? 0) + 1;
            }
        }
    }

    /**
     * Everything the map shows for the last $days days (today included),
     * with the same span before it for the changes.
     *
     * @return array<string, mixed>
     */
    public function overview(int $days): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $from = $today->subDays($days - 1);
        $before = $from->subDays($days);

        $now = [];
        $previous = [];
        $rows = $this->db->table('bouncer_map_days')
            ->where('day', '>=', $before->toDateString())
            // Raw only for sum() and the in-period flag; the date is bound.
            ->selectRaw('country, class, day >= ? as in_span, sum(hits) as hits', [$from->toDateString()])
            ->groupBy('country', 'class', 'in_span')
            ->get();

        foreach ($rows as $row) {
            $current = (bool) $row->in_span;
            $current ? ($now[$row->country][$row->class] = (int) $row->hits) : ($previous[$row->country][$row->class] = (int) $row->hits);
        }

        // Requests per country per day for the last 14 days, for the hover card.
        $trend = [];
        $start = $today->subDays(13);

        foreach ($this->db->table('bouncer_map_days')->where('day', '>=', $start->toDateString())
            // Raw only for sum(); no input reaches it.
            ->selectRaw('country, day, sum(hits) as hits')->groupBy('country', 'day')->get() as $row) {
            $trend[$row->country][(int) $start->diffInDays(CarbonImmutable::parse($row->day, 'UTC'))] = (int) $row->hits;
        }

        return [
            'days' => $days,
            'countries' => $now,
            'previous' => array_map(fn (array $classes) => array_sum($classes), $previous),
            'trend' => array_map(function (array $byDay) {
                $out = array_fill(0, 14, 0);

                foreach ($byDay as $i => $hits) {
                    $out[$i] = $hits;
                }

                return $out;
            }, $trend),
            'updated' => time(),
        ];
    }

    /**
     * One country's dossier: its busiest bots, its hours of day (last 7
     * days, UTC) for people, bots and turned-away requests, and 14 days.
     *
     * @return array<string, mixed>
     */
    public function country(string $country, int $days): array
    {
        $from = CarbonImmutable::now('UTC')->startOfDay()->subDays($days - 1)->toDateString();

        $bots = $this->db->table('bouncer_map_bots')
            ->where('country', $country)->where('day', '>=', $from)
            // Raw only for sum(); no input reaches it.
            ->selectRaw('bot, sum(hits) as hits')->groupBy('bot')->orderByDesc('hits')->limit(6)->get()
            ->map(fn ($row) => ['name' => $row->bot, 'hits' => (int) $row->hits, 'ai' => Recorder::isAi($row->bot)])
            ->all();

        $hours = ['people' => array_fill(0, 24, 0), 'bots' => array_fill(0, 24, 0), 'blocked' => array_fill(0, 24, 0)];
        $group = ['P' => 'people', 'H' => 'people', 'M' => 'people', 'S' => 'bots', 'A' => 'bots', 'B' => 'bots', 'X' => 'blocked', 'Y' => 'blocked', 'F' => 'blocked', 'D' => 'blocked', 'Z' => 'blocked'];

        foreach ($this->db->table('bouncer_map_hours')->where('country', $country)->get(['hour', 'class', 'hits']) as $row) {
            $hours[$group[$row->class] ?? 'bots'][(int) substr((string) $row->hour, 11, 2)] += (int) $row->hits;
        }

        $start = CarbonImmutable::now('UTC')->startOfDay()->subDays(13);
        $trend = array_fill(0, 14, 0);

        foreach ($this->db->table('bouncer_map_days')->where('country', $country)->where('day', '>=', $start->toDateString())
            // Raw only for sum(); no input reaches it.
            ->selectRaw('day, sum(hits) as hits')->groupBy('day')->get() as $row) {
            $trend[(int) $start->diffInDays(CarbonImmutable::parse($row->day, 'UTC'))] = (int) $row->hits;
        }

        return ['country' => $country, 'bots' => $bots, 'hours' => $hours, 'trend' => $trend];
    }

    /**
     * Add counts to a table's rows: read the rows these keys already have,
     * then write the sums. One fold runs at a time (LOCK), so nothing else
     * changes them in between, and every database's upsert can do it.
     *
     * @param array<string, array<string, array<string, int>>> $counts key => country => column value => hits
     */
    protected function add(string $table, string $key, string $column, array $counts): void
    {
        if ($counts === []) {
            return;
        }

        $existing = [];

        foreach ($this->db->table($table)->whereIn($key, array_keys($counts))->get([$key, 'country', $column, 'hits']) as $row) {
            $existing[$row->$key.'|'.$row->country.'|'.$row->$column] = (int) $row->hits;
        }

        $rows = [];

        foreach ($counts as $k => $countries) {
            foreach ($countries as $country => $values) {
                foreach ($values as $value => $hits) {
                    $rows[] = [$key => $k, 'country' => $country, $column => $value, 'hits' => $hits + ($existing[$k.'|'.$country.'|'.$value] ?? 0)];
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db->table($table)->upsert($chunk, [$key, 'country', $column], ['hits']);
        }
    }
}
