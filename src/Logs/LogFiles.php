<?php

namespace YSiteKit\Logs;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The *.log files in storage/logs (laravel.log, slow-requests.log, …) for
 * Systém > Záznamy (LogsController) and the sites' system pages. Only names
 * from this listing are ever opened, so a request can't reach another file.
 */
final class LogFiles
{
    /** Read at most this much from the end - a line can be a whole stack trace. */
    private const MAX_BYTES = 2 * 1024 * 1024;

    /** @return Collection<int, array{name: string, size: int, modifiedAt: Carbon}> newest first */
    public static function all(): Collection
    {
        return collect(glob(storage_path('logs/*.log')) ?: [])
            ->filter(fn (string $path) => is_file($path) && is_readable($path))
            ->map(fn (string $path) => [
                'name' => basename($path),
                'size' => (int) filesize($path),
                'modifiedAt' => Carbon::createFromTimestamp((int) filemtime($path), config('app.timezone')),
            ])
            ->sortByDesc('modifiedAt')
            ->values();
    }

    /** The full path of a listed file, null for any other name. */
    public static function path(string $name): ?string
    {
        return self::all()->contains('name', $name) ? storage_path('logs/'.$name) : null;
    }

    /**
     * The last $lines lines, oldest first - read backwards in chunks, so a
     * log of hundreds of MB costs no more than a small one.
     *
     * @return array{text: string, isCut: bool} isCut: the file has more above
     */
    public static function tail(string $path, int $lines): array
    {
        $size = (int) filesize($path);
        $handle = fopen($path, 'rb');
        $buffer = '';
        $position = $size;

        while ($position > 0 && substr_count($buffer, "\n") <= $lines && strlen($buffer) < self::MAX_BYTES) {
            $chunk = min(65536, $position);
            $position -= $chunk;
            fseek($handle, $position);
            $buffer = fread($handle, $chunk).$buffer;
        }

        fclose($handle);

        $all = explode("\n", rtrim($buffer, "\n"));
        $kept = array_slice($all, -$lines);

        return [
            // A chunk can start mid-character - invalid UTF-8 breaks the JSON.
            'text' => mb_scrub(implode("\n", $kept), 'UTF-8'),
            'isCut' => $position > 0 || count($all) > count($kept),
        ];
    }
}
