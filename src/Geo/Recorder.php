<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Geo;

use ErnestDefoe\Bouncer\Agents;
use ErnestDefoe\Bouncer\Settings;
use ErnestDefoe\Bouncer\Verdict;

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
 */
class Recorder
{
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
        protected Storage $storage,
    ) {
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

        $this->storage->append($country.' '.$class.($bot !== null ? ' '.self::token($bot) : ''));
    }

    /** Count a guest's request by its verdict (bots by name), if it counts at all. */
    public function count(Verdict $verdict, string $ip, ?string $edgeCountry, bool $api): void
    {
        $class = self::classify($verdict, $api);

        if ($class !== null) {
            $this->record($ip, $class, in_array($class, ['S', 'A', 'B', 'Y'], true) ? $verdict->bot : null, $edgeCountry);
        }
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
