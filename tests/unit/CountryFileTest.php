<?php

namespace ErnestDefoe\Bouncer\Tests\unit;

use ErnestDefoe\Bouncer\Geo\Countries;
use ErnestDefoe\Bouncer\Geo\CountryFile;
use ErnestDefoe\Bouncer\Geo\Storage;
use Flarum\Foundation\Paths;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The country file, built from a small DB-IP-shaped CSV with gaps, overlaps,
 * unknown rows and both address families. The fixtures are shared with
 * Crawler Guard on WoltLab: the same CSV must build the same bytes there.
 */
class CountryFileTest extends TestCase
{
    protected const FIXTURES = __DIR__.'/../fixtures/geo';

    protected string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/bouncer-geo-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/bouncer', 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/bouncer/countries.bin');
        @rmdir($this->dir.'/bouncer');
        @rmdir($this->dir);
    }

    protected function build(): string
    {
        $rows = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), file(self::FIXTURES.'/sample.csv', FILE_IGNORE_NEW_LINES));

        return CountryFile::build($rows, 0);
    }

    protected function countries(string $binary): Countries
    {
        file_put_contents($this->dir.'/bouncer/countries.bin', $binary);

        return new Countries(new Storage(new Paths(['base' => $this->dir, 'public' => $this->dir, 'storage' => $this->dir])));
    }

    #[Test]
    public function the_file_is_the_same_byte_for_byte_as_the_shared_reference()
    {
        $this->assertSame(trim((string) file_get_contents(self::FIXTURES.'/expected.sha256')), hash('sha256', $this->build()));
    }

    #[Test]
    public function every_address_finds_its_country()
    {
        $countries = $this->countries($this->build());

        foreach (json_decode((string) file_get_contents(self::FIXTURES.'/expected.json'), true) as $ip => $expected) {
            $this->assertSame($expected, $countries->find($ip), $ip);
        }
    }

    #[Test]
    public function an_empty_source_still_builds_a_file_that_knows_nothing()
    {
        $countries = $this->countries(CountryFile::build([], 0));

        $this->assertNull($countries->find('8.8.8.8'));
        $this->assertNull($countries->find('2001:db8::1'));
    }

    #[Test]
    public function no_file_or_a_foreign_file_answers_unknown()
    {
        $paths = new Paths(['base' => $this->dir, 'public' => $this->dir, 'storage' => $this->dir]);
        $this->assertNull((new Countries(new Storage($paths)))->find('8.8.8.8'));

        $this->assertNull($this->countries('not a country file')->find('8.8.8.8'));
    }
}
