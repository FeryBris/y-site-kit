<?php

namespace YSiteKit\Queue;

use Illuminate\Support\Carbon;

/**
 * Notices a /run-schedule call the hosting killed (time or memory): it can't
 * log anything itself, so the next one does. The running call keeps its start
 * time in a file it holds locked; a file with a time and no lock is left from
 * a call that never finished.
 */
final class QueueRunMarker
{
    /** @var resource|null */
    private $file = null;

    /** Marks the run as started; when the previous one began, if it never finished. */
    public function begin(): ?Carbon
    {
        $file = @fopen(self::path(), 'c+');

        // Another run is still busy (or the file can't be written) - nothing to say.
        if (! $file || ! flock($file, LOCK_EX | LOCK_NB)) {
            return null;
        }

        $this->file = $file;
        $unfinished = (int) stream_get_contents($file);
        $this->write((string) now()->timestamp);

        return $unfinished ? Carbon::createFromTimestamp($unfinished, config('app.timezone')) : null;
    }

    public function finish(): void
    {
        if ($this->file) {
            $this->write('');
            fclose($this->file);
            $this->file = null;
        }
    }

    private function write(string $content): void
    {
        ftruncate($this->file, 0);
        rewind($this->file);
        fwrite($this->file, $content);
        fflush($this->file);
    }

    public static function path(): string
    {
        return config('y-site-kit.scheduler.state_path').'/queue-run';
    }
}
