<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Geo;

use Flarum\Foundation\Paths;

/**
 * Which country an address is in, from the file CountryFile builds.
 *
 * No database and no network: a lookup reads the header once per request,
 * then one index entry and one small run of records (IPv4) or a handful of
 * 17-byte records (IPv6) from a file the operating system keeps in memory.
 */
class Countries
{
    public const FILE = 'countries.bin';

    /** @var resource|null */
    protected $handle = null;

    protected bool $opened = false;

    /** @var list<string> */
    protected array $codes = [];

    /** @var array{0: int, 1: int, 2: int, 3: int} offsets of index 4, records 4, index 6, records 6 */
    protected array $offsets = [0, 0, 0, 0];

    /** @param string|null $file another file than storage's (a freshly built one, before it replaces it) */
    public function __construct(
        protected Paths $paths,
        protected ?string $file = null,
    ) {
    }

    public function file(): string
    {
        return $this->file ?? $this->paths->storage.'/bouncer/'.self::FILE;
    }

    public function available(): bool
    {
        return $this->open() !== null;
    }

    /** The two-letter code, or null when the address is unknown or there is no file yet. */
    public function find(string $ip): ?string
    {
        $address = @inet_pton($ip);

        if ($address === false) {
            return null;
        }

        // An IPv4 address written as IPv6 (::ffff:a.b.c.d).
        if (strlen($address) === 16 && str_starts_with($address, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            $address = substr($address, 12);
        }

        $handle = $this->open();

        if ($handle === null) {
            return null;
        }

        $four = strlen($address) === 4;
        [$index, $records] = $four ? [$this->offsets[0], $this->offsets[1]] : [$this->offsets[2], $this->offsets[3]];
        $size = $four ? 5 : 17;
        $prefix = unpack('n', $address)[1];

        fseek($handle, $index + $prefix * 4);
        $bounds = unpack('Nlo/Nhi', (string) fread($handle, 8));

        if ($bounds === false) {
            return null;
        }

        $lo = $bounds['lo'];
        $hi = $bounds['hi'];

        if ($four) {
            fseek($handle, $records + $lo * 5);
            $run = (string) fread($handle, ($hi - $lo + 1) * 5);
            $read = fn (int $i) => substr($run, ($i - $lo) * 5, 5);
        } else {
            $read = function (int $i) use ($handle, $records): string {
                fseek($handle, $records + $i * 17);

                return (string) fread($handle, 17);
            };
        }

        // The last record in lo..hi that starts at or below the address.
        while ($lo < $hi) {
            $mid = ($lo + $hi + 1) >> 1;

            if (strcmp(substr($read($mid), 0, $size - 1), $address) <= 0) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        $record = $read($lo);
        $country = strlen($record) === $size ? ord($record[$size - 1]) : 0;

        return $country === 0 ? null : ($this->codes[$country] ?? null);
    }

    /** @return resource|null */
    protected function open()
    {
        if ($this->opened) {
            return $this->handle;
        }

        $this->opened = true;
        $file = $this->file();
        $handle = is_file($file) ? @fopen($file, 'rb') : false;

        if ($handle === false) {
            return null;
        }

        $bytes = (string) fread($handle, CountryFile::HEADER);
        $header = strlen($bytes) === CountryFile::HEADER ? unpack('a4magic/Cversion/x3/Nbuilt/Nfour/Nsix/ncodes', $bytes) : false;

        if ($header === false || $header['magic'] !== CountryFile::MAGIC || $header['version'] !== CountryFile::VERSION) {
            fclose($handle);

            return null;
        }

        $this->codes = str_split((string) fread($handle, $header['codes'] * 2), 2);
        $index4 = CountryFile::HEADER + $header['codes'] * 2;
        $records4 = $index4 + CountryFile::INDEX;
        $index6 = $records4 + $header['four'] * 5;
        $this->offsets = [$index4, $records4, $index6, $index6 + CountryFile::INDEX];

        return $this->handle = $handle;
    }
}
