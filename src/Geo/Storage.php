<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Geo;

use ErnestDefoe\Bouncer\Network\Networks;
use Flarum\Foundation\Paths;

/**
 * Every file the map touches, in storage/bouncer (the root of Bouncer's
 * filesystem disk): this minute's counts, the minutes waiting to be added
 * up, and the country file.
 *
 * Plain file calls by path on purpose, and only here: counting a request
 * needs an append in one write, the lookup seeks into an 8 MB file, and a
 * new country file replaces the old with an atomic rename. A Flysystem disk
 * can do none of these without reading or rewriting whole files, and
 * resolving one costs milliseconds on a request that has 20 µs to spend.
 */
class Storage
{
    /** A minute's file stops growing here, about 40,000 requests (a flood still shows, as this much). */
    public const MAX_BYTES = 512 * 1024;

    /**
     * Minutes waiting after which counting stops: half a day without the
     * scheduler. Disk use stays bounded, and the Map tab says why.
     */
    public const MAX_PENDING = 720;

    public const COUNTRIES = 'countries.bin';

    public function __construct(
        protected Paths $paths,
    ) {
    }

    public function directory(): string
    {
        return Networks::directory($this->paths);
    }

    public function countries(): string
    {
        return $this->directory().'/'.self::COUNTRIES;
    }

    /** Add a line to this minute's counts. One write under 4 KB in append mode lands whole, so no lock. */
    public function append(string $line): void
    {
        $directory = $this->directory().'/geo';
        $file = $directory.'/'.gmdate('YmdHi').'.log';

        if (is_file($file)) {
            if (filesize($file) > self::MAX_BYTES) {
                return;
            }
        } elseif (is_dir($directory)) {
            // The minute's first request: once a minute, see that the scheduler keeps up.
            if (count(glob($directory.'/*.log') ?: []) >= self::MAX_PENDING) {
                return;
            }
        } elseif (! @mkdir($directory, 0775, true) && ! is_dir($directory)) { // standards-ok: plain file call by design, see the class comment
            return;
        }

        file_put_contents($file, $line."\n", FILE_APPEND); // standards-ok: plain file call by design, see the class comment
    }

    /** @return list<string> finished minutes, oldest first, as "YmdHi" */
    public function minutes(): array
    {
        $before = gmdate('YmdHi', time() - 60);
        $minutes = [];

        foreach (glob($this->directory().'/geo/*.log') ?: [] as $file) {
            $minute = basename($file, '.log');

            if (strcmp($minute, $before) <= 0) {
                $minutes[] = $minute;
            }
        }

        sort($minutes);

        return $minutes;
    }

    /**
     * Take a minute for adding up: renamed first, so a file that can't be
     * deleted afterwards is never counted twice.
     *
     * @return list<string>|null its lines, or null if it was already taken
     */
    public function claim(string $minute): ?array
    {
        $claim = $this->directory().'/geo/'.$minute.'.folding';

        if (! @rename($this->directory().'/geo/'.$minute.'.log', $claim)) { // standards-ok: plain file call by design, see the class comment
            return null;
        }

        return file($claim, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    }

    /** A claimed minute's counts are in the database: drop the file. */
    public function done(string $minute): void
    {
        @unlink($this->directory().'/geo/'.$minute.'.folding'); // standards-ok: plain file call by design, see the class comment
    }

    /** Adding up failed: put a claimed minute back for the next try. */
    public function release(string $minute): void
    {
        @rename($this->directory().'/geo/'.$minute.'.folding', $this->directory().'/geo/'.$minute.'.log'); // standards-ok: plain file call by design, see the class comment
    }

    /** Drop minute files older than two days that something kept from being added up. */
    public function prune(): void
    {
        // Two globs: GLOB_BRACE doesn't exist on Alpine's musl, where many Flarum images run.
        foreach ([...glob($this->directory().'/geo/*.log') ?: [], ...glob($this->directory().'/geo/*.folding') ?: []] as $file) {
            if (filemtime($file) < time() - 2 * 86400) {
                @unlink($file); // standards-ok: plain file call by design, see the class comment
            }
        }
    }

    /**
     * Bytes from an open country file.
     *
     * @param resource $handle
     */
    public function read($handle, int $offset, int $length): string
    {
        fseek($handle, $offset);

        return (string) fread($handle, $length);
    }

    /** @param resource $handle */
    public function close($handle): void
    {
        fclose($handle);
    }

    /** @return array<string, mixed> the country outlines shipped with Bouncer, for the Map tab */
    public function world(): array
    {
        return (array) json_decode((string) file_get_contents(__DIR__.'/../../resources/map/world.json'), true);
    }

    /** @return resource|null the country file (or another one), opened for reading */
    public function open(?string $file = null)
    {
        $file ??= $this->countries();
        $handle = is_file($file) ? @fopen($file, 'rb') : false; // standards-ok: plain file call by design, see the class comment

        return $handle === false ? null : $handle;
    }

    /** A path in storage/bouncer for a download or a file being built. */
    public function temporary(string $name): string
    {
        $directory = $this->directory();

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) { // standards-ok: plain file call by design, see the class comment
            throw new \RuntimeException("Could not create {$directory}.");
        }

        return $directory.'/'.$name;
    }

    public function write(string $file, string $contents): void
    {
        if (file_put_contents($file, $contents) === false) { // standards-ok: plain file call by design, see the class comment
            throw new \RuntimeException("Could not write {$file}.");
        }
    }

    /** Swap a built file in for the live one, in one atomic step. */
    public function replace(string $built): void
    {
        if (! rename($built, $this->countries())) { // standards-ok: plain file call by design, see the class comment
            $this->delete($built);

            throw new \RuntimeException('Could not replace '.$this->countries().'.');
        }
    }

    public function delete(string $file): void
    {
        if (is_file($file)) {
            unlink($file); // standards-ok: plain file call by design, see the class comment
        }
    }

    /**
     * Lines from a gzipped file, one at a time.
     *
     * @return \Generator<int, string>
     */
    public function gzipLines(string $file): \Generator
    {
        $handle = gzopen($file, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('DB-IP\'s file is not a gzip file.');
        }

        try {
            while (($line = gzgets($handle, 512)) !== false) {
                yield rtrim($line, "\r\n");
            }
        } finally {
            gzclose($handle);
        }
    }
}
