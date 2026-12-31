<?php

namespace YSiteKit\WeeklySummary;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use YSiteKit\Modules;

/**
 * Sends the summary of the last week or month (`weekly_summary.period`;
 * scheduled Monday morning or on the 1st, `weekly_summary.day` and `time`):
 * each recipient their e-mail, unless every section is empty. A period goes
 * out once - a second run (the scheduler's catch-up, by hand) does nothing
 * without --force. --preview=e-mail prints what that user
 * would get; --dry-run lists the recipients and their sections.
 */
class SendWeeklySummary extends Command
{
    protected $signature = 'weekly-summary:send
        {--preview= : Print the summary a user (their e-mail) would get, send nothing}
        {--dry-run : List the recipients and their sections, send nothing}
        {--force : Send even if this period\'s summary went out already}
        {--date= : The week or month before this date (default: today)}';

    protected $description = 'E-mail the weekly (or monthly) summary to the admins who receive it';

    public function handle(): int
    {
        if (! Modules::enabled(Modules::WEEKLY_SUMMARY)) {
            $this->components->warn('The weekly-summary module is off (config/y-site-kit.php).');

            return self::FAILURE;
        }

        $period = SummaryPeriod::last(null, $this->option('date') ? CarbonImmutable::parse((string) $this->option('date')) : null);

        if ($email = $this->option('preview')) {
            return $this->preview((string) $email, $period);
        }

        $recipients = WeeklySummary::recipients();
        $dry = (bool) $this->option('dry-run');
        $lock = 'y-site-kit:weekly-summary:'.$period->key();

        if (! $dry && ! $this->option('force') && Cache::get($lock)) {
            $this->info("The summary of {$period->label()} went out already (--force to send again).");

            return self::SUCCESS;
        }

        $sent = 0;
        foreach ($recipients as $recipient) {
            $sections = WeeklySummary::sections($period, $recipient);
            $email = $recipient->getAttribute('email');

            if ($sections === []) {
                $this->line("  {$email}: nothing this {$period->unit} - not sent");

                continue;
            }

            $this->line("  {$email}: ".implode(', ', array_map(fn (SummarySection $section) => $section->title, $sections)));

            if (! $dry) {
                Notification::send($recipient, new WeeklySummaryMail($period, $sections));
                $sent++;
            }
        }

        if (! $dry) {
            Cache::put($lock, true, now()->addDays($period->isMonth() ? 40 : 8));
        }

        $this->info(($dry ? 'Dry run: ' : '')."{$period->label()} - {$sent} e-mail(s) sent, {$recipients->count()} recipient(s).");

        return self::SUCCESS;
    }

    private function preview(string $email, SummaryPeriod $period): int
    {
        $model = config('y-site-kit.weekly_summary.user_model') ?: config('auth.providers.users.model');
        $user = $model ? $model::query()->where('email', $email)->first() : null;

        if (! $user) {
            $this->error("No user {$email}.");

            return self::FAILURE;
        }

        $sections = WeeklySummary::sections($period, $user);
        $this->info($period->label().($sections === [] ? ' - every section is empty, nothing would be sent.' : ''));

        foreach ($sections as $section) {
            $this->newLine();
            $this->line("<options=bold>{$section->title}</>");
            foreach ($section->lines as $line) {
                $this->line("  - {$line}");
            }
            if ($section->link) {
                $this->line("  {$section->link}");
            }
        }

        return self::SUCCESS;
    }
}
