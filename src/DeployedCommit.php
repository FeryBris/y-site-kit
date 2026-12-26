<?php

namespace YSiteKit;

use Illuminate\Support\Carbon;

/**
 * The commit the site runs - read from .git without running git (a web
 * request on the shared hosting can't start processes). The deploy is a
 * `git pull`, so the branch ref's file time is when it arrived. The
 * subject and date come from the commit object while it's a loose one
 * (after a `git gc` it's packed, and only the hash is shown).
 */
final class DeployedCommit
{
    /** @return array{hash: string, branch: ?string, deployedAt: ?Carbon, committedAt: ?Carbon, subject: ?string}|null */
    public static function read(?string $gitDir = null): ?array
    {
        $gitDir ??= base_path('.git');
        $head = @file_get_contents($gitDir.'/HEAD');

        if ($head === false) {
            return null;
        }

        $head = trim($head);
        $branch = null;
        $refFile = null;

        if (str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            $branch = basename($ref);
            $refFile = $gitDir.'/'.$ref;
            $hash = is_file($refFile) ? trim((string) file_get_contents($refFile)) : self::packedRef($gitDir, $ref);
        } else {
            $hash = $head; // detached HEAD
        }

        if (! $hash || ! preg_match('/^[0-9a-f]{40}$/', $hash)) {
            return null;
        }

        $deployedFile = $refFile && is_file($refFile) ? $refFile : $gitDir.'/HEAD';
        [$committedAt, $subject] = self::commitObject($gitDir, $hash);

        return [
            'hash' => $hash,
            'branch' => $branch,
            'deployedAt' => Carbon::createFromTimestamp((int) filemtime($deployedFile), config('app.timezone')),
            'committedAt' => $committedAt,
            'subject' => $subject,
        ];
    }

    private static function packedRef(string $gitDir, string $ref): ?string
    {
        foreach (@file($gitDir.'/packed-refs', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_ends_with($line, ' '.$ref)) {
                return strtok($line, ' ');
            }
        }

        return null;
    }

    /** @return array{0: ?Carbon, 1: ?string} */
    private static function commitObject(string $gitDir, string $hash): array
    {
        $compressed = @file_get_contents($gitDir.'/objects/'.substr($hash, 0, 2).'/'.substr($hash, 2));
        $object = $compressed !== false ? @gzuncompress($compressed) : false;

        if (! $object || ! str_starts_with($object, 'commit ')) {
            return [null, null];
        }

        [$headers, $message] = explode("\n\n", substr($object, strpos($object, "\0") + 1), 2) + [1 => ''];
        $committedAt = preg_match('/^committer .* (\d+) [+-]\d{4}$/m', $headers, $match)
            ? Carbon::createFromTimestamp((int) $match[1], config('app.timezone'))
            : null;

        return [$committedAt, strtok($message, "\n") ?: null];
    }
}
