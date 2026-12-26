<?php

namespace Modules\Transaction\Entities;

use Illuminate\Database\Eloquent\Model;

/** Value-only correction of the moving HPP of one or more products. Quantities never change. */
class HppAdjustment extends Model
{
    protected $table = 'hpp_adjustments';

    protected $fillable = ['code', 'reason', 'total_difference', 'status', 'created_by'];

    protected $casts = ['total_difference' => 'float'];

    public function items()
    {
        return $this->hasMany(HppAdjustmentItem::class);
    }
}
