<?php

namespace ErnestDefoe\Bouncer\Tests\integration\api;

use ErnestDefoe\Bouncer\Geo\CountryFile;
use ErnestDefoe\Bouncer\Geo\Ledger;
use ErnestDefoe\Bouncer\Geo\Recorder;
use ErnestDefoe\Bouncer\Geo\Storage;
use ErnestDefoe\Bouncer\Tests\integration\BouncerTestCase;
use Flarum\Foundation\Paths;
use PHPUnit\Framework\Attributes\Test;

/**
 * The world map: a guest's request becomes one line in this minute's file
 * (no query), the scheduler folds the lines into per-country totals, and
 * only admins can read them.
 */
class MapTest extends BouncerTestCase
{
    /** In the shared fixture, 8.8.8.0/23 is the United States. */
    protected const US = '8.8.8.8';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareDatabase(['users' => [$this->normalUser()]]);
    }

    protected function storage(): string
    {
        return $this->app()->getContainer()->make(Paths::class)->storage.'/bouncer';
    }

    /** Install the fixture country file, and start with no counts. */
    protected function countries(): void
    {
        $rows = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), file(__DIR__.'/../../fixtures/geo/sample.csv', FILE_IGNORE_NEW_LINES));
        @mkdir($this->storage().'/geo', 0775, true);
        file_put_contents($this->storage().'/countries.bin', CountryFile::build($rows, 0));

        foreach (glob($this->storage().'/geo/*.log') ?: [] as $file) {
            unlink($file);
        }
    }

    /** @return list<string> every line recorded so far */
    protected function lines(): array
    {
        $lines = [];

        foreach (glob($this->storage().'/geo/*.log') ?: [] as $file) {
            array_push($lines, ...file($file, FILE_IGNORE_NEW_LINES));
        }

        return $lines;
    }

    #[Test]
    public function requests_are_counted_by_country_and_kind_without_a_query()
    {
        $this->app();
        $this->countries();
        $db = $this->database();
        $db->flushQueryLog();
        $db->enableQueryLog();

        $this->get('/', [], self::US);
        $this->get('/', ['User-Agent' => self::GPTBOT], self::US);
        $this->get('/wp-login.php', [], self::US);
        $this->get('/', [], '203.0.113.9');

        $queries = array_column($db->getQueryLog(), 'query');
        $db->disableQueryLog();

        $this->assertSame(['US H', 'US Y GPTBot', 'US Z', '-- H'], $this->lines());

        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('bouncer_map', $sql);
        }
    }

    #[Test]
    public function nothing_is_counted_when_the_admin_turns_it_off()
    {
        $this->setting(self::P.'country_stats', false);
        $this->app();
        $this->countries();

        $this->get('/', [], self::US);

        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function folded_counts_reach_the_admin_and_nobody_else()
    {
        $this->app();
        $this->countries();
        $this->get('/', [], self::US);
        $this->get('/', ['User-Agent' => self::GPTBOT], self::US);

        // Make this minute's file look a few minutes old, as the scheduler would find it.
        foreach (glob($this->storage().'/geo/*.log') as $file) {
            rename($file, $this->storage().'/geo/'.gmdate('YmdHi', time() - 300).'.log');
        }

        $this->assertSame(1, $this->app()->getContainer()->make(Ledger::class)->fold());
        $this->assertSame([], $this->lines(), 'folded files are deleted');

        $guest = $this->send($this->request('GET', '/api/bouncer/map'));
        $member = $this->send($this->request('GET', '/api/bouncer/map', ['authenticatedAs' => 2]));
        $this->assertContains($guest->getStatusCode(), [401, 403]);
        $this->assertSame(403, $member->getStatusCode());

        $admin = $this->send($this->request('GET', '/api/bouncer/map', ['authenticatedAs' => 1])->withQueryParams(['filter' => ['days' => '7']]));
        $this->assertSame(200, $admin->getStatusCode(), (string) $admin->getBody());
        $data = json_decode((string) $admin->getBody(), true);

        $us = $data['countries']['US'];
        ksort($us);
        $this->assertSame(['H' => 1, 'Y' => 1], $us);
        $this->assertSame(7, $data['days']);

        $country = $this->send($this->request('GET', '/api/bouncer/map/country', ['authenticatedAs' => 1])->withQueryParams(['filter' => ['code' => 'US', 'days' => '7']]));
        $dossier = json_decode((string) $country->getBody(), true);
        $this->assertSame([['name' => 'GPTBot', 'hits' => 1, 'ai' => true]], $dossier['bots']);
        $this->assertSame(1, array_sum($dossier['hours']['people']));
        $this->assertSame(1, array_sum($dossier['hours']['blocked']));

        // Folding the same minute twice is impossible: a second fold finds nothing.
        $this->assertSame(0, $this->app()->getContainer()->make(Ledger::class)->fold());
    }

    #[Test]
    public function a_member_counts_once_per_session_and_never_on_the_api()
    {
        $this->app();
        $this->countries();

        $this->send($this->from('GET', '/api/discussions', [], self::US)->withAttribute('bypassCsrfToken', true));
        $this->send($this->request('GET', '/api/discussions', ['authenticatedAs' => 2]));
        $this->send($this->request('GET', '/', ['authenticatedAs' => 2]));

        $this->assertContains('-- M', $this->lines(), 'a member counts once, from the forum page');
        $this->assertSame(1, count(array_filter($this->lines(), fn ($l) => str_ends_with($l, ' M'))));
    }

    #[Test]
    public function a_minute_that_cannot_be_deleted_is_never_counted_twice()
    {
        $this->app();
        $this->countries();
        $file = $this->storage().'/geo/'.gmdate('YmdHi', time() - 300).'.log';
        file_put_contents($file, "US H\n");
        $claim = substr($file, 0, -4).'.folding';
        // Something already took the claim's name: rename fails, so the file isn't counted at all yet.
        mkdir($claim);
        $ledger = $this->app()->getContainer()->make(Ledger::class);

        $this->assertSame(0, $ledger->fold());
        rmdir($claim);
        $this->assertSame(1, $ledger->fold());
        $this->assertSame(0, $ledger->fold());
        $this->assertSame(1, (int) $this->database()->table('bouncer_map_days')->sum('hits'));
    }

    #[Test]
    public function counting_pauses_when_the_scheduler_falls_half_a_day_behind()
    {
        $this->app();
        $this->countries();

        for ($i = 0; $i < Storage::MAX_PENDING; $i++) {
            touch($this->storage().'/geo/'.gmdate('YmdHi', time() - 120 - 60 * $i).'.log');
        }

        $this->get('/', [], self::US);

        $this->assertFalse(is_file($this->storage().'/geo/'.gmdate('YmdHi').'.log'));
    }

    #[Test]
    public function no_route_of_the_forum_or_api_looks_like_a_probe()
    {
        $container = $this->app()->getContainer();
        $paths = [];

        foreach (['flarum.forum.routes' => '', 'flarum.api.routes' => '/api'] as $collection => $prefix) {
            foreach ($container->make($collection)->getRoutes() as $route) {
                $paths[] = $prefix.$route['path'];
            }
        }

        $this->assertGreaterThan(30, count($paths));

        foreach ($paths as $path) {
            $this->assertFalse(Recorder::probe($path), $path);
        }
    }

    #[Test]
    public function classes_are_one_letter_and_distinct_without_case()
    {
        $this->assertSame(count(Ledger::CLASSES), count(array_unique(array_map('strtolower', Ledger::CLASSES))));
        $this->assertSame(['P', 'H'], array_values(array_intersect(Ledger::CLASSES, ['P', 'H'])));
        $this->assertSame(Recorder::class, get_class($this->app()->getContainer()->make(Recorder::class)));
    }
}
