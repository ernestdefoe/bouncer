<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Geo;

use ErnestDefoe\Bouncer\Agents;
use ErnestDefoe\Bouncer\Settings;
use ErnestDefoe\Bouncer\Verdict;
use Flarum\Foundation\Paths;

/**
 * Counts a request for the map: one short line ("DE A gptbot") appended to
 * this minute's file. No query and no address kept; Ledger folds the files
 * into per-country totals.
 *
 * Classes (one letter each, distinct without case: MySQL's usual collation
 * ignores it): P person who solved the challenge, H other person, M member
 * session, S verified search engine, A AI crawler, B other bot or tool,
 * X turned away, Y AI crawler turned away, F fake search engine, D
 * data-centre address sent to the challenge, Z scanner probe.
 *
 * Plain file calls on purpose, here and in Countries and CountryUpdater: an
 * append in one write, seeks into an 8 MB file and an atomic rename, none of
 * which a Flysystem disk can do without reading or rewriting whole files on
 * every request. The files live in storage/bouncer, Bouncer's own disk.
 */
class Recorder
{
    /** A minute's file stops growing here, about 40,000 requests (a flood still shows, as this much). */
    public const MAX_BYTES = 512 * 1024;

    /**
     * Unfolded minutes after which counting stops: half a day without the
     * scheduler. Disk use stays bounded, and the Map tab says why.
     */
    public const MAX_PENDING = 720;

    /**
     * First path segments only other software has. Any segment starting with
     * a dot (/.env, /.git/config) or ending in .php (/wp-login.php) is a
     * probe too: Flarum has no such routes, and its slugs and usernames
     * can't contain dots. Only the first segment is matched by name, so a
     * tag, user or discussion called "vendor" or "owa" never counts.
     */
    public const PROBES = [
        'wp-admin', 'wp-content', 'wp-includes', 'phpmyadmin', 'pma', 'cgi-bin',
        'vendor', 'boaform', 'actuator', 'server-status', 'owa', 'autodiscover',
    ];

    public function __construct(
        protected Settings $settings,
        protected Countries $countries,
        protected Paths $paths,
    ) {
    }

    public function directory(): string
    {
        return $this->paths->storage.'/bouncer/geo';
    }

    /**
     * @param string|null $edgeCountry Cloudflare's CF-IPCountry, only when the
     *                                 request reached us through Cloudflare
     */
    public function record(string $ip, string $class, ?string $bot = null, ?string $edgeCountry = null): void
    {
        if (! $this->settings->countryStats()) {
            return;
        }

        $country = $edgeCountry !== null && preg_match('/^[A-Z]{2}$/', $edgeCountry) && $edgeCountry !== 'XX' && $edgeCountry !== 'T1'
            ? $edgeCountry
            : ($this->countries->find($ip) ?? '--');

        $file = $this->directory().'/'.gmdate('YmdHi').'.log';

        if (is_file($file)) {
            if (filesize($file) > self::MAX_BYTES) {
                return;
            }
        } elseif (is_dir($this->directory())) {
            // The minute's first request: once a minute, see that the scheduler keeps up.
            if (count(glob($this->directory().'/*.log') ?: []) >= self::MAX_PENDING) {
                return;
            }
        } else {
            // Two first requests may race to create it; either one is fine.
            @mkdir($this->directory(), 0775, true);
        }

        // One write under 4 KB in append mode lands whole, so no lock.
        file_put_contents($file, $country.' '.$class.($bot !== null ? ' '.self::token($bot) : '')."\n", FILE_APPEND);
    }

    /** The class a guest's verdict counts as, or null when it isn't counted. */
    public static function classify(Verdict $verdict, bool $api): ?string
    {
        if (in_array($verdict->reason, ['allowed_ip', 'allowed_agent'], true)) {
            return null;
        }

        if ($verdict->action !== Verdict::PASS) {
            return match (true) {
                $verdict->reason === 'fake_engine' => 'F',
                $verdict->reason === 'datacentre' => 'D',
                self::isAi($verdict->bot) => 'Y',
                default => 'X',
            };
        }

        return match ($verdict->reason) {
            'engine' => 'S',
            'bot' => self::isAi($verdict->bot) ? 'A' : 'B',
            'friendly', 'engine_unverified' => 'B',
            // The forum's own pages count people once per page; their API calls would count them again.
            'pass' => $api ? null : 'P',
            default => $api ? null : 'H',
        };
    }

    public static function probe(string $path): bool
    {
        $segments = array_values(array_filter(explode('/', strtolower($path)), fn (string $s) => $s !== ''));

        if ($segments === []) {
            return false;
        }

        if (in_array($segments[0], self::PROBES, true)) {
            return true;
        }

        foreach ($segments as $segment) {
            if (str_starts_with($segment, '.') || str_ends_with($segment, '.php')) {
                return true;
            }
        }

        return false;
    }

    /** Training crawlers, AI search and assistants; SEO tools are other bots. */
    public static function isAi(?string $name): bool
    {
        foreach (Agents::BOTS as $bot) {
            if ($bot[0] === $name) {
                return $bot[2] !== 'seo';
            }
        }

        return false;
    }

    /** A bot's name as one safe word for the line. */
    protected static function token(string $name): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), 0, 48);
    }
}
