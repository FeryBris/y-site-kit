<?php

namespace YSiteKit\Frontend;

/**
 * The site's frontend sources: its own resources/ and, since the shared
 * frontend moved into the y-ui-kit package (node_modules/y-ui-kit), the
 * package's files under the same paths - the overlay: a site file at the
 * same path wins; the site's package.json "y-ui-kit" > "exclude" (drift.conf
 * globs: ** any folders, * within one) keeps package files out, as if the
 * site had deleted them.
 *
 * Whatever reads the sources (ui-texts:unused, the features list) asks here,
 * so a text only a shared component uses is never "unused", and click-to-edit
 * counts where the package brings it.
 */
final class FrontendSources
{
    public const PACKAGE = 'node_modules/y-ui-kit';

    /** The package's folder in this site (it may not be installed: no Node on the host). */
    public static function packageDir(): string
    {
        return base_path(self::PACKAGE);
    }

    public static function packageInstalled(): bool
    {
        return is_dir(self::packageDir().'/scripts');
    }

    /**
     * The folders the frontend code is in: resources/scripts and the
     * package's scripts (when installed).
     *
     * @return list<string>
     */
    public static function scriptDirs(): array
    {
        return array_values(array_filter(
            [resource_path('scripts'), self::packageInstalled() ? self::packageDir().'/scripts' : null],
            fn (?string $dir) => $dir !== null && is_dir($dir),
        ));
    }

    /** @return list<string> the site's package.json "y-ui-kit" > "exclude" */
    public static function excludes(): array
    {
        $json = json_decode((string) @file_get_contents(base_path('package.json')), true);

        return array_values(array_filter(
            (array) ($json['y-ui-kit']['exclude'] ?? []),
            'is_string',
        ));
    }

    /** Whether a site path (resources/...) is on the site's exclude list. */
    public static function isExcluded(string $sitePath): bool
    {
        foreach (self::excludes() as $glob) {
            if (preg_match(self::globPattern($glob), $sitePath)) {
                return true;
            }
        }

        return false;
    }

    /** A file's path in a site (resources/...), a package file's too; null for anything else. */
    public static function sitePath(string $file): ?string
    {
        $file = str_replace('\\', '/', $file);
        foreach (array_unique([self::packageDir(), (string) realpath(self::packageDir())]) as $dir) {
            $dir = str_replace('\\', '/', $dir);
            if ($dir !== '' && str_starts_with($file, $dir.'/')) {
                $relative = substr($file, strlen($dir) + 1);

                return preg_match('#^(scripts|styles)/#', $relative) ? 'resources/'.$relative : null;
            }
        }
        $base = str_replace('\\', '/', base_path()).'/';

        return str_starts_with($file, $base.'resources/') ? substr($file, strlen($base)) : null;
    }

    /**
     * A package file the site doesn't take: excluded, or the site has its
     * own file at that path (which is read instead).
     */
    public static function isShadowed(string $file): bool
    {
        $sitePath = self::sitePath($file);
        if ($sitePath === null || ! self::inPackage($file)) {
            return false;
        }

        return self::isExcluded($sitePath) || file_exists(base_path($sitePath));
    }

    /** Whether the site has this file or folder (resources/...): its own, or the package's it takes. */
    public static function has(string $sitePath): bool
    {
        $sitePath = trim($sitePath, '/');
        if (file_exists(base_path($sitePath))) {
            return true;
        }
        if (! self::packageInstalled()) {
            return false;
        }
        $inPackage = self::packageDir().'/'.substr($sitePath, strlen('resources/'));
        if (is_file($inPackage)) {
            return ! self::isExcluded($sitePath);
        }
        if (! is_dir($inPackage)) {
            return false;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($inPackage, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! self::isExcluded($sitePath.'/'.substr(str_replace('\\', '/', $file->getPathname()), strlen($inPackage) + 1))) {
                return true;
            }
        }

        return false;
    }

    private static function inPackage(string $file): bool
    {
        $file = str_replace('\\', '/', $file);
        foreach (array_unique([self::packageDir(), (string) realpath(self::packageDir())]) as $dir) {
            if ($dir !== '' && str_starts_with($file, str_replace('\\', '/', $dir).'/')) {
                return true;
            }
        }

        return false;
    }

    /** drift.conf's globs as a regex: ** any folders (also none), * within one folder. */
    private static function globPattern(string $glob): string
    {
        $rx = preg_quote($glob, '#');
        $rx = str_replace(['\*\*/', '\*\*', '\*', '\?'], ["\0", "\1", '[^/]*', '[^/]'], $rx);
        $rx = str_replace(["\0", "\1"], ['(?:.*/)?', '.*'], $rx);

        return '#^'.$rx.'$#';
    }
}
