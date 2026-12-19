<?php

namespace App\Models;

use App\Casts\CurrencyAmount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CheckoutSession extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAYMENT_INITIATED = 'payment_initiated';

    public const STATUS_AWAITING_CONFIRMATION = 'awaiting_confirmation';

    public const STATUS_AUTHORIZED = 'authorized';

    public const STATUS_CAPTURED = 'captured';

    public const STATUS_ORDER_CREATED = 'order_created';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    /** review_reason codes for sessions handed to staff (card 3.6). */
    public const REVIEW_PSP_UNREACHABLE = 'psp_unreachable';

    public const REVIEW_PSP_UNCLEAR = 'psp_answer_unclear';

    public const REVIEW_PSP_STILL_PENDING = 'psp_still_pending';

    public const REVIEW_ORDER_FAILED = 'order_failed';

    /** The store order exists but could not be marked paid. */
    public const REVIEW_MARK_PAID_FAILED = 'mark_paid_failed';

    public const REVIEW_NO_PAYMENT_RECORD = 'paid_without_payment_record';

    public const REVIEW_RECONCILE_ERROR = 'reconcile_error';

    public const REVIEW_PAID_AFTER_CLOSE = 'paid_after_close';

    /** Flagged while waiting on the PSP, then reported paid: the order is placed automatically. */
    public const REVIEW_PAID_AFTER_FLAG = 'paid_after_flag';

    /** The PSP reports another paid amount or currency than the session's: never ordered automatically (card 3.12). */
    public const REVIEW_AMOUNT_MISMATCH = 'amount_mismatch';

    /** A payment approved at the PSP after the session stopped taking payments: left untaken (card 3.16). */
    public const REVIEW_PAYMENT_NOT_TAKEN = 'payment_not_taken';

    /** Flagged while the payment was still open: a later paid answer lifts the flag. */
    public const PAYMENT_REVIEW_REASONS = [
        self::REVIEW_PSP_UNREACHABLE,
        self::REVIEW_PSP_UNCLEAR,
        self::REVIEW_PSP_STILL_PENDING,
    ];

    /** Open and unpaid: a payment may still be taken for the session (card 3.16). */
    public const PAYABLE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PAYMENT_INITIATED,
        self::STATUS_AWAITING_CONFIRMATION,
    ];

    public const ALL_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PAYMENT_INITIATED,
        self::STATUS_AWAITING_CONFIRMATION,
        self::STATUS_AUTHORIZED,
        self::STATUS_CAPTURED,
        self::STATUS_ORDER_CREATED,
        self::STATUS_FAILED,
        self::STATUS_EXPIRED,
    ];

    public const VALID_TRANSITIONS = [
        self::STATUS_PENDING => [self::STATUS_PAYMENT_INITIATED, self::STATUS_FAILED],
        self::STATUS_PAYMENT_INITIATED => [self::STATUS_AWAITING_CONFIRMATION, self::STATUS_AUTHORIZED, self::STATUS_CAPTURED, self::STATUS_FAILED, self::STATUS_EXPIRED],
        self::STATUS_AWAITING_CONFIRMATION => [self::STATUS_AUTHORIZED, self::STATUS_FAILED],
        self::STATUS_AUTHORIZED => [self::STATUS_CAPTURED, self::STATUS_FAILED],
        self::STATUS_CAPTURED => [self::STATUS_ORDER_CREATED, self::STATUS_FAILED],
        self::STATUS_ORDER_CREATED => [],
        self::STATUS_FAILED => [],
        self::STATUS_EXPIRED => [],
    ];

    protected $fillable = [
        'tenant_id',
        'session_uuid',
        'idempotency_key',
        'status',
        'psp_type',
        'amount',
        'currency',
        'country',
        'customer_email',
        'customer_email_is_guest_fallback',
        'customer_phone',
        'customer_id',
        'shipping_address',
        'line_items',
        'shopify_cart_id',
        'fallback_url',
        'failure_reason',
        'expires_at',
        'reconcile_attempts',
        'last_reconciled_at',
        'needs_review_at',
        'review_reason',
    ];

    protected $casts = [
        'shipping_address' => 'array',
        'line_items' => 'array',
        'amount' => CurrencyAmount::class,
        'customer_email_is_guest_fallback' => 'boolean',
        'expires_at' => 'datetime',
        'reconcile_attempts' => 'integer',
        'last_reconciled_at' => 'datetime',
        'needs_review_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class, 'checkout_session_id');
    }

    public function shopifyOrderMapping(): HasOne
    {
        return $this->hasOne(ShopifyOrderMapping::class, 'checkout_session_id');
    }

    /**
     * The transaction to place the order with: the latest paid one, else the latest.
     */
    public function paidTransaction(): ?PaymentTransaction
    {
        return $this->paymentTransactions()
            ->whereIn('status', [PaymentTransaction::STATUS_AUTHORIZED, PaymentTransaction::STATUS_CAPTURED])
            ->latest('id')
            ->first()
            ?? $this->paymentTransactions()->latest('id')->first();
    }

    public function hasAmountMismatch(): bool
    {
        return $this->review_reason === self::REVIEW_AMOUNT_MISMATCH;
    }

    public function acceptsPayment(): bool
    {
        return in_array($this->status, self::PAYABLE_STATUSES, true) && ! $this->hasAmountMismatch();
    }

    public function isInState(string $state): bool
    {
        return $this->status === $state;
    }

    public function canTransitionTo(string $targetState): bool
    {
        $allowed = self::VALID_TRANSITIONS[$this->status] ?? [];

        return in_array($targetState, $allowed, true);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [
            self::STATUS_ORDER_CREATED,
            self::STATUS_FAILED,
            self::STATUS_EXPIRED,
        ], true);
    }
}
