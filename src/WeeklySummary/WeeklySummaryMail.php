<?php

namespace YSiteKit\WeeklySummary;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The weekly summary as an e-mail (Markdown, so the site's mail theme
 * styles it; the recipient's language when the user prefers one).
 */
class WeeklySummaryMail extends Notification
{
    /** @param  list<SummarySection>  $sections */
    public function __construct(
        public readonly SummaryPeriod $period,
        public readonly array $sections,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $site = (string) (config('y-site-kit.weekly_summary.site_name') ?: config('app.name'));

        return (new MailMessage)
            ->subject(WeeklySummary::text('subject', ['site' => $site, 'period' => $this->period->label()]))
            ->markdown('y-site-kit::mail.weekly-summary', [
                'site' => $site,
                'period' => $this->period,
                'sections' => $this->sections,
                'intro' => WeeklySummary::text('intro', ['site' => $site, 'period' => $this->period->label()]),
                'footer' => WeeklySummary::text('footer'),
            ]);
    }
}
