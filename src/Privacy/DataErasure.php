<?php

namespace YSiteKit\Privacy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A record that someone's personal data was erased - why, when asked, by whom and what (counts only). */
class DataErasure extends Model
{
    public const REASON_USER_REQUEST = 'user_request';

    public const REASON_EMAIL_REQUEST = 'email_request';

    public const REASON_ADMIN = 'admin';

    public const UPDATED_AT = null;

    protected $table = 'data_erasures';

    protected $fillable = ['reason', 'requested_at', 'erased_by', 'summary'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'summary' => 'array',
        ];
    }

    public function erasedBy(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'erased_by');
    }
}
