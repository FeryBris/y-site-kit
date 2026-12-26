<?php

namespace YSiteKit\Errors;

use Illuminate\Database\Eloquent\Model;

/**
 * One distinct application error (same class, file and line), with how often
 * and when it happened - written by ErrorReporter. Table error_logs (the
 * migration: php artisan vendor:publish --tag=y-site-kit-migrations).
 */
class ErrorLog extends Model
{
    public $timestamps = false;

    protected $table = 'error_logs';

    protected $fillable = [
        'fingerprint',
        'class',
        'message',
        'file',
        'line',
        'url',
        'method',
        'user_id',
        'trace',
        'occurrences',
        'first_seen_at',
        'last_seen_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }
}
