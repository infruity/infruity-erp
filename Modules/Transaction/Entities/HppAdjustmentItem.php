<?php

namespace Modules\Transaction\Entities;

use Illuminate\Database\Eloquent\Model;
use Modules\Master\Entities\Product;

class HppAdjustmentItem extends Model
{
    public $timestamps = false;

    protected $table = 'hpp_adjustment_items';

    protected $fillable = ['product_id', 'qty', 'old_hpp', 'new_hpp', 'difference'];

    protected $casts = ['qty' => 'float', 'old_hpp' => 'float', 'new_hpp' => 'float', 'difference' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
