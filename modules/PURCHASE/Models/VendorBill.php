<?php

namespace Modules\PURCHASE\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\ACCOUNTS\Models\Journal;
use Modules\INVENTORY\Models\Warehouse;
use Modules\PARTNER\Models\Partner;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class VendorBill extends Model
{
    use LogsActivity, SoftDeletes;

    protected $table = 'purchase_bills';

    protected $guarded = [];

    protected $casts = ['bill_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'subtotal' => 'decimal:2', 'discount_amount' => 'decimal:2', 'vat_amount' => 'decimal:2', 'total_amount' => 'decimal:2', 'paid_amount' => 'decimal:2', 'posted_at' => 'datetime', 'vat_recoverable' => 'boolean'];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'vendor_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'order_id');
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'receipt_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class, 'journal_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(VendorBillItem::class, 'bill_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PurchasePayment::class, 'bill_id');
    }

    /** Debit notes raised against this bill — the posted ones reduce its outstanding. */
    public function returns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class, 'bill_id');
    }

    /** Assets this bill capitalised — the rows a void must account for. */
    public function assets(): HasMany
    {
        return $this->hasMany(\Modules\ACCOUNTS\Models\FixedAsset::class, 'bill_id');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isPosted(): bool
    {
        return $this->status === 'posted';
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('purchase_bill')->logAll()->logOnlyDirty()->setDescriptionForEvent(fn (string $e) => "PB {$e}");
    }
}
