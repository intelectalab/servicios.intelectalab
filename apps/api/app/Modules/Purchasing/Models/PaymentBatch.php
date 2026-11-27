<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Finance\Models\FinancialAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class PaymentBatch extends Model
{
    public const ACCESS_RESOURCE = 'payables';

    public const STATUSES = [
        'DRAFT' => 'Borrador',
        'SUBMITTED' => 'Por aprobar',
        'APPROVED' => 'Aprobado',
        'SENT' => 'Archivo generado',
        'CONFIRMED' => 'Confirmado y pagado',
        'REJECTED' => 'Rechazado',
        'CANCELLED' => 'Anulado',
    ];

    public const FORMATS = [
        'BCP' => 'Telecrédito BCP (.txt)',
        'BBVA' => 'BBVA Net Cash (.txt)',
        'INTERBANK' => 'Interbank (.txt)',
        'GENERICO' => 'Genérico / Excel (.csv)',
    ];

    protected $table = 'payment_batches';

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'tenant_id', 'number', 'financial_account_id', 'currency', 'payment_date', 'file_format',
        'item_count', 'total_amount', 'status', 'approved_by', 'approved_at', 'sent_at',
        'confirmed_at', 'note', 'rejection_reason', 'lock_version', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'payment_date' => 'date',
        'approved_at' => 'datetime',
        'sent_at' => 'datetime',
        'confirmed_at' => 'datetime',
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

    public function items(): HasMany
    {
        return $this->hasMany(PaymentBatchItem::class, 'batch_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }
}
