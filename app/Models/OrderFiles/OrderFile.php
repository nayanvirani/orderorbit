<?php

namespace App\Models\OrderFiles;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One file for one item of one order. */
class OrderFile extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['file_data'];

    protected $casts = ['notified' => 'boolean'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(OrderFileOrder::class, 'order_file_order_id');
    }
}
