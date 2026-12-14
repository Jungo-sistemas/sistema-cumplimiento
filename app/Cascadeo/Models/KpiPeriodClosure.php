<?php

namespace App\Cascadeo\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class KpiPeriodClosure extends Model
{
    protected $table = 'cascadeo_period_closures';

    protected $fillable = ['company_id', 'year', 'month', 'closed_by', 'closed_at', 'reopened_by', 'reopened_at'];

    protected $casts = [
        'closed_at'   => 'datetime',
        'reopened_at' => 'datetime',
    ];

    public function closedBy()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopenedBy()
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    public function isClosed(): bool
    {
        return $this->reopened_at === null;
    }

    public static function isMonthClosed(int $companyId, int $year, int $month): bool
    {
        return self::where('company_id', $companyId)
            ->where('year', $year)
            ->where('month', $month)
            ->whereNull('reopened_at')
            ->exists();
    }
}
