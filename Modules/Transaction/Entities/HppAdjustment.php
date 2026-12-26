<?php

namespace Modules\Transaction\Entities;

use Illuminate\Database\Eloquent\Model;

/** Value-only correction of the moving HPP of one or more products. Quantities never change. */
class HppAdjustment extends Model
{
    protected $table = 'hpp_adjustments';

    protected $fillable = ['code', 'reason', 'total_difference', 'sales_difference', 'waste_difference', 'effective_from', 'status', 'created_by'];

    protected $casts = ['total_difference' => 'float', 'sales_difference' => 'float', 'effective_from' => 'datetime'];

    /** A posted adjustment reaches back this many days, from 00:00 of that day. */
    public const BACKDATE_DAYS = 7;

    public static function windowStart(\DateTimeInterface $postedAt): \Carbon\Carbon
    {
        return \Carbon\Carbon::instance($postedAt)->subDays(self::BACKDATE_DAYS)->startOfDay();
    }

    public function items()
    {
        return $this->hasMany(HppAdjustmentItem::class);
    }
}
