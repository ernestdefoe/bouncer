<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Console;

use ErnestDefoe\Bouncer\Geo\Ledger;
use ErnestDefoe\Bouncer\Log;
use ErnestDefoe\Bouncer\Settings;
use Flarum\Console\AbstractCommand;

/**
 * Daily: deletes log rows older than the retention period, and the map's
 * totals older than theirs. Its
 * dependencies stay cheap to build, for the reason given on
 * {@see NetworksCommand}.
 */
class PruneCommand extends AbstractCommand
{
    public function __construct(
        protected Log $log,
        protected Settings $settings,
        protected Ledger $ledger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('bouncer:prune')
            ->setDescription('Delete Bouncer log entries and map totals older than their retention periods.');
    }

    protected function fire(): int
    {
        $deleted = $this->log->prune($this->settings->logDays());

        $this->ledger->prune();

        $this->info("Deleted $deleted log entries; pruned the map's totals.");

        return 0;
    }
}
