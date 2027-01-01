<?php

namespace YSiteKit\Mail;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One row of Systém > Odoslané e-maily (SentEmailsController). */
class SentEmailResource extends JsonResource
{
    /** @return array{id: int, sentAt: ?string, to: ?string, subject: ?string, type: string} */
    public function toArray(Request $request): array
    {
        /** @var EmailLog $log */
        $log = $this->resource;

        return [
            'id' => $log->id,
            'sentAt' => $log->sent_at->format(SentEmailsController::dateFormat()),
            'to' => $log->to,
            'subject' => $log->subject,
            'type' => SentEmailsController::label($log->notification_class),
        ];
    }
}
