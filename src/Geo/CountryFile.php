<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Geo;

/**
 * Builds the country lookup file from DB-IP's country CSV.
 *
 * One binary file, the same byte for byte as Crawler Guard's on WoltLab: a
 * header, the country codes, then per address family an index of 65,537
 * record numbers (one per leading 16 bits) and the records, each a range
 * start and a country number. Gaps between ranges become "unknown" records
 * and neighbours with the same country merge, so a lookup only ever looks
 * for the last start at or below the address.
 */
final class CountryFile
{
    public const MAGIC = 'BGEO';

    public const VERSION = 1;

    public const HEADER = 24;

    public const INDEX = 65537 * 4;

    /**
     * @param iterable<array<int, string|null>> $rows start, end, country code
     */
    public static function build(iterable $rows, int $builtAt): string
    {
        $codes = ['--' => 0];
        $four = [];
        $six = [];

        foreach ($rows as $row) {
            $start = @inet_pton(trim((string) ($row[0] ?? '')));
            $end = @inet_pton(trim((string) ($row[1] ?? '')));

            if ($start === false || $end === false || strlen($start) !== strlen($end) || strcmp($start, $end) > 0) {
                continue;
            }

            $code = strtoupper(trim((string) ($row[2] ?? '')));
            $country = $code !== 'ZZ' && preg_match('/^[A-Z]{2}$/', $code) ? ($codes[$code] ??= count($codes)) : 0;

            // One string per range keeps 700,000 of them in tens of megabytes, not hundreds.
            if (strlen($start) === 4) {
                $four[] = $start.$end.chr($country);
            } else {
                $six[] = $start.$end.chr($country);
            }
        }

        if (count($codes) > 256) {
            throw new \RuntimeException('The country list has more than 255 countries.');
        }

        [$records4, $index4, $count4] = self::family($four, 4);
        [$records6, $index6, $count6] = self::family($six, 16);

        return self::MAGIC.pack('CxxxNNNnxx', self::VERSION, $builtAt, $count4, $count6, count($codes))
            .implode('', array_keys($codes)).$index4.$records4.$index6.$records6;
    }

    /**
     * @param list<string> $ranges start, end and country number, packed
     * @return array{0: string, 1: string, 2: int} records, index, record count
     */
    private static function family(array $ranges, int $length): array
    {
        [$starts, $countries] = self::records($ranges, $length);
        $records = '';

        foreach ($starts as $i => $start) {
            $records .= $start.chr($countries[$i]);
        }

        return [$records, self::index($starts, $length), count($starts)];
    }

    /**
     * The ranges as records covering the whole family: gaps become unknown
     * (0), overlaps are clipped, and neighbours with one country merge.
     *
     * @param list<string> $ranges
     * @return array{0: list<string>, 1: list<int>} starts, country numbers
     */
    private static function records(array $ranges, int $length): array
    {
        // By start, then end: byte order is address order.
        sort($ranges, SORT_STRING);

        $starts = [];
        $countries = [];
        $add = function (string $start, int $country) use (&$starts, &$countries): void {
            if ($countries === [] || end($countries) !== $country) {
                $starts[] = $start;
                $countries[] = $country;
            }
        };

        // The first address no record covers yet; null once the family's last address is covered.
        $next = str_repeat("\0", $length);

        foreach ($ranges as $range) {
            $end = substr($range, $length, $length);

            if ($next === null) {
                break;
            }

            if (strcmp($end, $next) < 0) {
                continue;
            }

            $start = substr($range, 0, $length);

            if (strcmp($start, $next) > 0) {
                $add($next, 0);
            }

            // Byte comparison: max() would compare two digit-only strings as numbers.
            $add(strcmp($start, $next) > 0 ? $start : $next, ord($range[2 * $length]));
            $next = self::increment($end);
        }

        if ($next !== null) {
            $add($next, 0);
        }

        return [$starts, $countries];
    }

    /**
     * For each leading 16 bits, the record holding the first address that
     * starts with them; then the last record's number.
     *
     * @param list<string> $starts
     */
    private static function index(array $starts, int $length): string
    {
        $index = '';
        $count = count($starts);
        $record = 0;
        $padding = str_repeat("\0", $length - 2);

        for ($prefix = 0; $prefix < 65536; $prefix++) {
            $address = pack('n', $prefix).$padding;

            while ($record + 1 < $count && strcmp($starts[$record + 1], $address) <= 0) {
                $record++;
            }

            $index .= pack('N', $record);
        }

        return $index.pack('N', $count - 1);
    }

    /** The address after this one, or null past the last. */
    private static function increment(string $address): ?string
    {
        for ($i = strlen($address) - 1; $i >= 0; $i--) {
            if ($address[$i] !== "\xff") {
                return substr($address, 0, $i).chr(ord($address[$i]) + 1).str_repeat("\0", strlen($address) - $i - 1);
            }
        }

        return null;
    }
}
