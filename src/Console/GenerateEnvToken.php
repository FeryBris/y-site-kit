<?php

namespace YSiteKit\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Like key:generate, for a secret of ours: a random value written into .env
 * (the line replaced, or added at the end) and printed. Whatever uses the
 * old one is locked out until it gets the new one, so replacing one asks
 * first (--force skips that; --show only prints a value).
 */
abstract class GenerateEnvToken extends Command
{
    abstract protected function envKey(): string;

    abstract protected function configKey(): string;

    /** Who needs the new value - ends the question before replacing one. */
    abstract protected function replaceWarning(): string;

    /** Prints the new value, saying where it goes. */
    abstract protected function report(string $token): void;

    public function handle(): int
    {
        $token = Str::random(64);

        if ($this->option('show')) {
            $this->line($token);

            return self::SUCCESS;
        }

        $path = $this->laravel->environmentFilePath();

        if (! is_file($path)) {
            $this->components->error("{$path} doesn't exist.");

            return self::FAILURE;
        }

        $key = $this->envKey();
        $env = (string) file_get_contents($path);
        $pattern = '/^'.$key.'=(.*)$/m';
        $current = preg_match($pattern, $env, $match) ? trim($match[1], " \t\"'") : '';

        if ($current !== '' && ! $this->option('force')
            && ! $this->confirm("{$key} is already set. Replace it? {$this->replaceWarning()}")) {
            $this->components->warn('Token left as it was.');

            return self::FAILURE;
        }

        $line = $key.'='.$token;
        $env = preg_match($pattern, $env)
            ? preg_replace($pattern, $line, $env, 1)
            : rtrim($env, "\n")."\n".$line."\n";

        file_put_contents($path, $env);
        $this->laravel['config'][$this->configKey()] = $token;

        $this->report($token);

        if ($this->laravel->configurationIsCached()) {
            $this->components->warn('The config is cached - run php artisan config:cache to use the new token.');
        }

        return self::SUCCESS;
    }
}
