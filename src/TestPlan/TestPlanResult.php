<?php

namespace YSiteKit\TestPlan;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One manual test case's outcome and note (config/test-plan.php) - Systém > Testovací plán. */
class TestPlanResult extends Model
{
    public const STATUSES = ['passed', 'failed', 'skipped'];

    protected $table = 'test_plan_results';

    protected $fillable = ['case_key', 'status', 'note', 'user_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'));
    }
}
