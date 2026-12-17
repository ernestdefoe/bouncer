<?php

/*
 * What counting a request for the map costs: the country lookup, the stat of
 * this minute's file and the append, exactly as Recorder does them, for
 * 10,000 random IPv4 and IPv6 addresses.
 *
 *   php tools/bench-map.php /path/to/storage/bouncer/countries.bin
 *
 * (Get the file with `php flarum bouncer:map --download`.) Measured on Linux
 * with PHP 8.5 and DB-IP's December 2026 file (711,243 ranges): 11 µs a
 * request for IPv4 and for IPv6 (up to 22 µs in the busiest IPv6 blocks),
 * about 12 bytes written, no query. macOS is slower (about 50 µs).
 */

use ErnestDefoe\Bouncer\Geo\Countries;
use ErnestDefoe\Bouncer\Geo\Storage;
use Flarum\Foundation\Paths;

require __DIR__.'/../vendor/autoload.php';

$source = $argv[1] ?? '';

if (! is_file($source)) {
    fwrite(STDERR, "Usage: php tools/bench-map.php /path/to/countries.bin\n");
    exit(1);
}

$base = sys_get_temp_dir().'/bouncer-bench-'.getmypid();
mkdir($base.'/bouncer/geo', 0775, true);
copy($source, $base.'/bouncer/countries.bin');
$storage = new Storage(new Paths(['base' => $base, 'public' => $base, 'storage' => $base]));
$directory = $base.'/bouncer/geo';

mt_srand(1);
$families = [
    'IPv4' => array_map(fn () => long2ip(mt_rand(0, 0xFFFFFFFF)), range(1, 10000)),
    'IPv6' => array_map(fn () => inet_ntop(pack('n', 0x2000 + mt_rand(0, 0xFFF)).random_bytes(14)), range(1, 10000)),
];

foreach ($families as $family => $addresses) {
    $start = hrtime(true);

    foreach ($addresses as $ip) {
        // One lookup object per request, as in the forum.
        $country = (new Countries($storage))->find($ip) ?? '--';
        $file = $directory.'/'.gmdate('YmdHi').'.log';

        if (is_file($file) && filesize($file) > 5 * 1024 * 1024) {
            continue;
        }

        file_put_contents($file, $country." H\n", FILE_APPEND);
    }

    printf("%s: %.1f µs a request\n", $family, (hrtime(true) - $start) / count($addresses) / 1000);
}

array_map('unlink', glob($directory.'/*') ?: []);
rmdir($directory);
unlink($base.'/bouncer/countries.bin');
rmdir($base.'/bouncer');
rmdir($base);
