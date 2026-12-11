<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Invoice extends Model
{
    use BelongsToFirm, HasFactory, HasUuids, LogsActivity, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'matter_id', 'invoice_number', 'status',
        'subtotal', 'vat_amount', 'vat_rate', 'total',
        'discount_amount', 'discount_reason', 'due_date',
        'sent_at', 'paid_at', 'stripe_payment_intent_id', 'notes',
        'last_emailed_at', 'last_emailed_to', 'emails_sent_count',
    ];

    protected $appends = ['amount_paid', 'amount_outstanding'];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'total' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'due_date' => 'date',
            'sent_at' => 'datetime',
            'paid_at' => 'datetime',
            'last_emailed_at' => 'datetime',
            'emails_sent_count' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function firm(): BelongsTo
    {
        return $this->belongsTo(Firm::class);
    }

    /**
     * Staff see invoices on matters they can see; admins see the firm.
     * (Financial visibility itself is gated separately by canViewFinances.)
     */
    public function scopeVisibleTo($query, User $user)
    {
        if ($user->hasRole('super_admin') || $user->hasRole('firm_admin')) {
            return $query;
        }

        return $query->whereHas('matter', fn ($q) => $q->visibleTo($user));
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function lineItems(): HasMany
    {
        return $this->hasMany(InvoiceLineItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function emails(): HasMany
    {
        return $this->hasMany(InvoiceEmail::class);
    }

    /**
     * The contact shown in the "TO" block and used as the default recipient.
     * Prefers a client-role contact, then any contact on the matter.
     */
    public function clientContact(): ?Contact
    {
        return $this->matter?->primaryClientContact();
    }

    /**
     * The first contact on the matter with a usable email address. Used by
     * every send path so "no email address" is detected before an invoice is
     * marked as sent.
     */
    public function emailableClientContact(): ?Contact
    {
        return $this->matter?->emailableClientContact();
    }

    public function getAmountPaidAttribute(): float
    {
        // When payments are eager-loaded or aliased via withSum(... as amount_paid),
        // the DB attribute takes precedence and this accessor is never reached.
        if ($this->relationLoaded('payments')) {
            return (float) $this->payments->sum('amount');
        }

        return (float) $this->payments()->sum('amount');
    }

    public function getAmountOutstandingAttribute(): float
    {
        return max(0, round((float) $this->total - $this->amount_paid, 2));
    }
}
