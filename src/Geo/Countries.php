<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Geo;

/**
 * Which country an address is in, from the file CountryFile builds.
 *
 * No database and no network: a lookup reads the header once per request,
 * then one index entry and one small run of records (IPv4) or a handful of
 * 17-byte records (IPv6) from a file the operating system keeps in memory.
 */
class Countries
{
    /** @var resource|null */
    protected $handle = null;

    protected bool $opened = false;

    /** @var list<string> */
    protected array $codes = [];

    /** @var array{0: int, 1: int, 2: int, 3: int} offsets of index 4, records 4, index 6, records 6 */
    protected array $offsets = [0, 0, 0, 0];

    /** @param string|null $file another file than the live one (a freshly built one, before it replaces it) */
    public function __construct(
        protected Storage $storage,
        protected ?string $file = null,
    ) {
    }

    public function available(): bool
    {
        return $this->open() !== null;
    }

    /** The two-letter code, or null when the address is unknown or there is no file yet. */
    public function find(string $ip): ?string
    {
        $address = @inet_pton($ip);
        $handle = $address === false ? null : $this->open();

        if ($address === false || $handle === null) {
            return null;
        }

        // An IPv4 address written as IPv6 (::ffff:a.b.c.d).
        if (strlen($address) === 16 && str_starts_with($address, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            $address = substr($address, 12);
        }

        $index = strlen($address) === 4 ? $this->offsets[0] : $this->offsets[2];

        fseek($handle, $index + unpack('n', $address)[1] * 4);
        $bounds = unpack('Nlo/Nhi', (string) fread($handle, 8));

        if ($bounds === false) {
            return null;
        }

        $record = $this->search($handle, $address, $bounds['lo'], $bounds['hi']);
        $country = strlen($record) === strlen($address) + 1 ? ord($record[strlen($address)]) : 0;

        return $country === 0 ? null : ($this->codes[$country] ?? null);
    }

    /**
     * The last record in lo..hi that starts at or below the address. IPv4
     * reads the whole run at once (a few records); IPv6 runs can be long, so
     * it reads one record per step.
     *
     * @param resource $handle
     */
    protected function search($handle, string $address, int $lo, int $hi): string
    {
        $size = strlen($address) + 1;
        $records = $size === 5 ? $this->offsets[1] : $this->offsets[3];

        if ($size === 5) {
            fseek($handle, $records + $lo * 5);
            $run = (string) fread($handle, ($hi - $lo + 1) * 5);
            $first = $lo;
            $read = fn (int $i) => substr($run, ($i - $first) * 5, 5);
        } else {
            $read = function (int $i) use ($handle, $records): string {
                fseek($handle, $records + $i * 17);

                return (string) fread($handle, 17);
            };
        }

        while ($lo < $hi) {
            $mid = ($lo + $hi + 1) >> 1;

            if (strcmp(substr($read($mid), 0, $size - 1), $address) <= 0) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        return $read($lo);
    }

    /** @return resource|null */
    protected function open()
    {
        if ($this->opened) {
            return $this->handle;
        }

        $this->opened = true;
        $handle = $this->storage->open($this->file);

        if ($handle === null) {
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
