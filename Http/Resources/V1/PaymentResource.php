<?php

namespace Modules\Payment\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentTransaction;

/**
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'reference' => $this->reference,
            'gateway' => $this->gateway,
            'gateway_transaction_id' => $this->gateway_transaction_id,
            'amount' => (float) $this->amount,
            'fee_amount' => $this->fee_amount !== null ? (float) $this->fee_amount : null,
            'refunded_amount' => $this->getRefundedAmount(),
            'remaining_refundable_amount' => $this->getRemainingRefundableAmount(),
            'currency' => $this->currency,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'description' => $this->description,
            'error_message' => $this->error_message,
            'customer_name' => $this->customer_name,
            'customer_email' => $this->customer_email,
            'customer_phone' => $this->customer_phone,
            'metadata' => $this->metadata ?? [],
            'paid_at' => $this->paid_at?->toIso8601String(),
            'failed_at' => $this->failed_at?->toIso8601String(),
            'refunded_at' => $this->refunded_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'transactions' => $this->whenLoaded('transactions', fn () => $this->transactions->map(
                static fn (PaymentTransaction $tx): array => [
                    'id' => $tx->id,
                    'type' => $tx->type instanceof \BackedEnum ? $tx->type->value : $tx->type,
                    'gateway_reference' => $tx->gateway_reference,
                    'amount' => (float) $tx->amount,
                    'currency' => $tx->currency,
                    'status' => $tx->status,
                    'error_message' => $tx->error_message,
                    'created_at' => $tx->created_at?->toIso8601String(),
                ]
            )->values()->all()),
        ];
    }
}
