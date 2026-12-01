<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Core\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class PaymentBatchItem extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'payment_batch_items';

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'tenant_id', 'batch_id', 'payable_id', 'supplier_id', 'amount',
        'beneficiary_name', 'beneficiary_document', 'beneficiary_bank', 'beneficiary_account', 'beneficiary_cci',
        'status', 'supplier_payment_id', 'rejection_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->id)) {
                $model->id = (string) Str::uuid();
            }
        });
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PaymentBatch::class, 'batch_id');
    }

    public function payable(): BelongsTo
    {
        return $this->belongsTo(Payable::class, 'payable_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }
}
