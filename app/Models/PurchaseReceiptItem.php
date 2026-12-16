<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReceiptItem extends Model
{
    protected $fillable = [
        'purchase_receipt_id',
        'product_id',
        'presentation_id',
        'quantity',
        'factor_used',
        'base_quantity',
        'presentation_cost',
        'unit_base_cost',
        'subtotal',
        'batch_code',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'factor_used' => 'integer',
            'base_quantity' => 'integer',
            'presentation_cost' => 'decimal:4',
            'unit_base_cost' => 'decimal:4',
            'subtotal' => 'decimal:2',
            'expires_at' => 'date',
        ];
    }

    public function purchaseReceipt(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceipt::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function presentation(): BelongsTo
    {
        return $this->belongsTo(ProductPresentation::class);
    }
}
