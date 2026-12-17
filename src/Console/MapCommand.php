<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Console;

use ErnestDefoe\Bouncer\Geo\Countries;
use ErnestDefoe\Bouncer\Geo\CountryUpdater;
use ErnestDefoe\Bouncer\Geo\Ledger;
use Flarum\Console\AbstractCommand;
use Flarum\Http\UrlGenerator;
use Illuminate\Contracts\Cache\Repository as Cache;
use Symfony\Component\Console\Input\InputOption;

/**
 * The map's background work, run by the scheduler every minute only when
 * there is some: fold the finished minute files into totals, and download
 * DB-IP's country file when it is due or an admin asked.
 */
class MapCommand extends AbstractCommand
{
    /** An admin's "Download now", waiting for the scheduler. */
    public const REQUESTED = 'ernestdefoe-bouncer.map-download-requested';

    /** The last download's outcome, for the admin page. */
    public const STATE = 'ernestdefoe-bouncer.map-download-state';

    /** The forum's own country, for the map's "your server" pin. */
    public const SERVER = 'ernestdefoe-bouncer.map-server';

    public function __construct(
        protected Ledger $ledger,
        protected CountryUpdater $updater,
        protected Cache $cache,
        protected Countries $countries,
        protected UrlGenerator $url,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('bouncer:map')
            ->setDescription('Fold the map\'s counts into totals, and download the country file when it is due.')
            ->addOption('download', null, InputOption::VALUE_NONE, 'Download the country file now, due or not.');
    }

    protected function fire(): int
    {
        $folded = $this->ledger->fold();

        if ($folded > 0) {
            $this->info("Folded the counts of $folded minute files.");
        }

        $this->locateServer();

        if (! $this->cache->pull(self::REQUESTED) && ! $this->input->getOption('download') && ! $this->updater->due()) {
            return 0;
        }

        $this->cache->put(self::STATE, ['state' => 'running', 'at' => time()], 900);

        try {
            $result = $this->updater->update();
        } catch (\RuntimeException $e) {
            $this->cache->put(self::STATE, ['state' => 'failed', 'error' => $e->getMessage(), 'at' => time()], 86400);
            $this->error($e->getMessage().' The current country file is kept.');

            return 1;
        }

        $this->cache->put(self::STATE, ['state' => 'done', 'at' => time()] + $result, 86400);
        $this->cache->forget(self::SERVER);
        $this->locateServer();
        $this->info("Country file for {$result['month']}: {$result['rows']} ranges, {$result['countries']} countries.");

        return 0;
    }

    /**
     * Where the forum's own host name points, looked up here (never while a
     * page loads) and kept a day; nothing is pinned if it can't be placed.
     */
    protected function locateServer(): void
    {
        if ($this->cache->has(self::SERVER)) {
            return;
        }

        $host = (string) parse_url($this->url->to('forum')->base(), PHP_URL_HOST);
        $ip = $host !== '' ? gethostbyname($host) : '';

        $this->cache->put(self::SERVER, $ip !== $host && $ip !== '' ? ($this->countries->find($ip) ?? '') : '', 86400);
    }
}
