<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Geo;

use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Downloads DB-IP's free country database (CC BY 4.0) once a month and
 * builds the lookup file from it. All or nothing: a failed download or a
 * file that doesn't look right leaves the current one in place.
 */
class CountryUpdater
{
    public const URL = 'https://download.db-ip.com/free/dbip-country-lite-%s.csv.gz';

    /** The month of the file in use, "YYYY-MM". */
    public const SOURCE = 'ernestdefoe-bouncer.map_source';

    /** Set for a while after each try, so a failing source isn't asked every minute. */
    public const ATTEMPT = 'ernestdefoe-bouncer.map-download';

    public const MAX_BYTES = 64 * 1024 * 1024;

    public const MIN_ROWS = 100000;

    public function __construct(
        protected Countries $countries,
        protected SettingsRepositoryInterface $settings,
        protected Client $http,
        protected Cache $cache,
        protected Paths $paths,
    ) {
    }

    /**
     * Due when there is no file yet, or from the 2nd of a month whose file we
     * don't have (DB-IP publishes during the 1st). At most every 6 hours.
     */
    public function due(): bool
    {
        if ($this->cache->has(self::ATTEMPT)) {
            return false;
        }

        return ! is_file($this->countries->file())
            || ($this->settings->get(self::SOURCE) !== gmdate('Y-m') && (int) gmdate('j') >= 2);
    }

    /**
     * @return array{month: string, rows: int, countries: int}
     *
     * @throws \RuntimeException when nothing usable was downloaded; the current file stays
     */
    public function update(): array
    {
        $this->cache->put(self::ATTEMPT, 1, 6 * 3600);

        // Building holds every range in memory: about 100 MB for DB-IP's 700,000.
        if ($this->bytes((string) ini_get('memory_limit')) < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }

        $directory = dirname($this->countries->file());

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new \RuntimeException("Could not create {$directory}.");
        }

        $gz = $directory.'/countries.csv.gz';
        $month = $this->download($gz);
        $rows = 0;

        try {
            $binary = CountryFile::build($this->rows($gz, $rows), time());
        } finally {
            @unlink($gz);
        }

        if ($rows < self::MIN_ROWS) {
            throw new \RuntimeException("DB-IP's file for {$month} had only {$rows} rows.");
        }

        $temp = $directory.'/countries.bin.new';
        file_put_contents($temp, $binary);
        $check = new Countries($this->paths, $temp);

        if ($check->find('1.1.1.1') === null || $check->find('2001:4860:4860::8888') === null) {
            @unlink($temp);

            throw new \RuntimeException("DB-IP's file for {$month} doesn't place well-known addresses.");
        }

        if (! rename($temp, $this->countries->file())) {
            @unlink($temp);

            throw new \RuntimeException('Could not replace '.$this->countries->file().'.');
        }

        $this->settings->set(self::SOURCE, $month);
        $this->cache->forget(self::ATTEMPT);

        return ['month' => $month, 'rows' => $rows, 'countries' => (int) unpack('n', substr($binary, 20, 2))[1] - 1];
    }

    /** This month's file, or last month's early in a month before DB-IP has published. */
    protected function download(string $to): string
    {
        foreach ([gmdate('Y-m'), gmdate('Y-m', strtotime('first day of last month'))] as $month) {
            try {
                $this->http->get(sprintf(self::URL, $month), [
                    'sink' => $to,
                    'timeout' => 120,
                    'connect_timeout' => 10,
                    'allow_redirects' => false,
                    'headers' => ['User-Agent' => 'ernestdefoe-bouncer (+https://github.com/ernestdefoe/bouncer)'],
                    'on_headers' => function ($response) {
                        if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                            throw new \RuntimeException('DB-IP\'s file is larger than expected.');
                        }
                    },
                    'progress' => function ($total, $received) {
                        if ($received > self::MAX_BYTES) {
                            throw new \RuntimeException('DB-IP\'s file is larger than expected.');
                        }
                    },
                ]);

                return $month;
            } catch (ClientException $e) {
                @unlink($to);

                if ($e->getResponse()->getStatusCode() !== 404) {
                    throw new \RuntimeException('DB-IP answered '.$e->getResponse()->getStatusCode().'.', 0, $e);
                }
            } catch (GuzzleException $e) {
                @unlink($to);

                throw new \RuntimeException('Could not download from DB-IP: '.$e->getMessage(), 0, $e);
            }
        }

        throw new \RuntimeException('DB-IP has no file for this month or the last.');
    }

    /** @return \Generator<int, list<string|null>> */
    protected function rows(string $gz, int &$count): \Generator
    {
        $handle = gzopen($gz, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('DB-IP\'s file is not a gzip file.');
        }

        try {
            while (($line = gzgets($handle, 512)) !== false) {
                $count++;

                yield str_getcsv(rtrim($line, "\r\n"), ',', '"', '');
            }
        } finally {
            gzclose($handle);
        }
    }

    protected function bytes(string $limit): int
    {
        if ($limit === '-1') {
            return PHP_INT_MAX;
        }

        $value = (int) $limit;

        return match (strtolower(substr($limit, -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }
}
