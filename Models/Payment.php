<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;
use Modules\Payment\Contracts\RefundableGatewayInterface;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\TransactionType;
use Modules\Payment\Services\PaymentManager;

class Payment extends Model
{
    protected $table = 'payments';

    protected $guarded = ['id'];

    /**
     * Prevent accidental exposure of raw gateway payloads (e.g. Stripe client_secret) on serialization.
     *
     * @var list<string>
     */
    protected $hidden = ['raw_response'];

    protected $casts = [
        'amount' => 'decimal:2',
        'fee_amount' => 'decimal:2',
        'status' => PaymentStatus::class,
        'billing_address' => 'array',
        'shipping_address' => 'array',
        'metadata' => 'array',
        'raw_response' => 'array',
        'paid_at' => 'datetime',
        'failed_at' => 'datetime',
        'refunded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Payment $payment) {
            if (empty($payment->uuid)) {
                $payment->uuid = (string) Str::uuid();
            }

            if (empty($payment->reference)) {
                $payment->reference = 'PAY-'.strtoupper(Str::random(12));
            }
        });
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<PaymentTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class, 'payment_id')->orderByDesc('id');
    }

    public function isPaid(): bool
    {
        return $this->status === PaymentStatus::PAID;
    }

    public function isPending(): bool
    {
        return $this->status === PaymentStatus::PENDING;
    }

    public function isFailed(): bool
    {
        return $this->status === PaymentStatus::FAILED;
    }

    public function isRefunded(): bool
    {
        return in_array($this->status, [PaymentStatus::REFUNDED, PaymentStatus::PARTIALLY_REFUNDED]);
    }

    public static function toMinorUnits(float|int|string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function fromMinorUnits(int $minorUnits): float
    {
        return round($minorUnits / 100, 2);
    }

    public function canBeRefunded(): bool
    {
        return in_array($this->status, [PaymentStatus::PAID, PaymentStatus::PARTIALLY_REFUNDED], true)
            && $this->getRemainingRefundableMinorUnits() > 0;
    }

    /**
     * Check whether the underlying gateway driver supports refund operations.
     */
    public function supportsGatewayRefund(): bool
    {
        try {
            return app(PaymentManager::class)->driver($this->gateway) instanceof RefundableGatewayInterface;
        } catch (\Throwable) {
            return false;
        }
    }

    public function getRefundedMinorUnits(): int
    {
        $sum = $this->transactions()
            ->where('type', TransactionType::REFUND->value)
            ->where('status', 'success')
            ->sum('amount');

        return self::toMinorUnits($sum ?? 0);
    }

    public function getPendingRefundMinorUnits(): int
    {
        $sum = $this->transactions()
            ->where('type', TransactionType::REFUND->value)
            ->where('status', 'pending')
            ->sum('amount');

        return self::toMinorUnits($sum ?? 0);
    }

    public function getRefundedAmount(): float
    {
        return self::fromMinorUnits($this->getRefundedMinorUnits());
    }

    public function getRemainingRefundableMinorUnits(): int
    {
        return max(
            0,
            self::toMinorUnits($this->amount) - $this->getRefundedMinorUnits() - $this->getPendingRefundMinorUnits()
        );
    }

    public function getRemainingRefundableAmount(): float
    {
        return self::fromMinorUnits($this->getRemainingRefundableMinorUnits());
    }

    public function markAsPaid(?string $gatewayTransactionId = null, array $raw = []): void
    {
        $this->update([
            'status' => PaymentStatus::PAID,
            'gateway_transaction_id' => $gatewayTransactionId ?? $this->gateway_transaction_id,
            'paid_at' => $this->paid_at ?? now(),
            'raw_response' => array_merge($this->raw_response ?? [], $raw),
        ]);
    }

    public function markAsFailed(string $errorMessage, ?string $gatewayTransactionId = null, array $raw = []): void
    {
        $this->update([
            'status' => PaymentStatus::FAILED,
            'gateway_transaction_id' => $gatewayTransactionId ?? $this->gateway_transaction_id,
            'error_message' => $errorMessage,
            'failed_at' => $this->failed_at ?? now(),
            'raw_response' => array_merge($this->raw_response ?? [], $raw),
        ]);
    }

    /**
     * Synchronize payment refund status from recorded successful refund ledger transactions.
     */
    public function syncRefundStatus(): void
    {
        $totalRefundedMinor = $this->getRefundedMinorUnits();
        if ($totalRefundedMinor <= 0) {
            return;
        }

        $newStatus = $totalRefundedMinor >= self::toMinorUnits($this->amount)
            ? PaymentStatus::REFUNDED
            : PaymentStatus::PARTIALLY_REFUNDED;

        $this->update([
            'status' => $newStatus,
            'refunded_at' => now(),
        ]);
    }

    public function markAsRefunded(?float $refundAmount = null): void
    {
        $recordedMinor = $this->getRefundedMinorUnits();
        $fallbackMinor = $refundAmount !== null ? max(0, self::toMinorUnits($refundAmount)) : 0;
        $totalRefundedMinor = max($recordedMinor, $fallbackMinor);

        if ($totalRefundedMinor <= 0) {
            return;
        }

        $newStatus = $totalRefundedMinor >= self::toMinorUnits($this->amount)
            ? PaymentStatus::REFUNDED
            : PaymentStatus::PARTIALLY_REFUNDED;

        $this->update([
            'status' => $newStatus,
            'refunded_at' => now(),
        ]);
    }

    // Scopes
    public function scopePaid($query)
    {
        return $query->where('status', PaymentStatus::PAID);
    }

    public function scopePending($query)
    {
        return $query->where('status', PaymentStatus::PENDING);
    }

    public function scopeGateway($query, string $gateway)
    {
        return $query->where('gateway', $gateway);
    }
}
