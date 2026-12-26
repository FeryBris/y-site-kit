<?php

namespace YSiteKit\Tests\Fixtures;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use YSiteKit\Errors\ErrorLog;

final class TestErrorOccurred extends Notification
{
    public function __construct(public ErrorLog $log) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Error: '.$this->log->class);
    }
}
