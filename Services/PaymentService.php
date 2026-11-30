<?php

namespace Modules\Payment\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Payment\Contracts\AuthorizableGatewayInterface;
use Modules\Payment\Contracts\InquirableGatewayInterface;
use Modules\Payment\Contracts\PaymentGatewayInterface;
use Modules\Payment\Contracts\RefundableGatewayInterface;
use Modules\Payment\Contracts\WebhookGatewayInterface;
use Modules\Payment\DTO\PaymentChargeRequest;
use Modules\Payment\DTO\PaymentResponse;
use Modules\Payment\DTO\RefundRequest;
use Modules\Payment\DTO\RefundResponse;
use Modules\Payment\DTO\WebhookResult;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\TransactionType;
use Modules\Payment\Events\PaymentCreated;
use Modules\Payment\Events\PaymentFailed;
use Modules\Payment\Events\PaymentProcessing;
use Modules\Payment\Events\PaymentRefunded;
use Modules\Payment\Events\PaymentSucceeded;
use Modules\Payment\Events\PaymentWebhookReceived;
use Modules\Payment\Exceptions\GatewayNotFoundException;
use Modules\Payment\Exceptions\PaymentException;
use Modules\Payment\Exceptions\UnsupportedOperationException;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentTransaction;

class PaymentService
{
    public function __construct(
        protected PaymentManager $manager
    ) {}

    /**
     * Get the underlying PaymentManager instance.
     */
    public function getManager(): PaymentManager
    {
        return $this->manager;
    }

    /**
     * Get a specific gateway driver.
     *
     * @throws GatewayNotFoundException
     */
    public function gateway(?string $name = null): PaymentGatewayInterface
    {
        return $this->manager->driver($name);
    }

    /**
     * Process an immediate charge through a payment gateway.
     */
    public function charge(PaymentChargeRequest $request, ?string $gateway = null): PaymentResponse
    {
        $driver = $this->gateway($gateway);
        $gatewayId = $driver->getId();

        if (! $driver->isAvailable()) {
            throw new PaymentException("Payment gateway [{$gatewayId}] is not available.", 'GATEWAY_UNAVAILABLE');
        }

        if (! is_finite($request->amount) || Payment::toMinorUnits($request->amount) <= 0) {
            throw new PaymentException('Payment amount must be greater than zero.', 'INVALID_AMOUNT');
        }

        $supportedCurrencies = array_map('strtoupper', $driver->getSupportedCurrencies());
        if (! empty($supportedCurrencies) && ! in_array(strtoupper($request->currency), $supportedCurrencies, true)) {
            throw new PaymentException("Currency [{$request->currency}] is not supported by gateway [{$gatewayId}].", 'UNSUPPORTED_CURRENCY');
        }

        $reference = $request->reference ?: 'PAY-'.strtoupper(Str::random(12));
        $chargeRequest = $request->reference ? $request : $request->withReference($reference);

        // 1. Create Payment record in DB
        $payment = Payment::create([
            'uuid' => (string) Str::uuid(),
            'payable_type' => $chargeRequest->payable ? get_class($chargeRequest->payable) : null,
            'payable_id' => $chargeRequest->payable?->getKey(),
            'gateway' => $gatewayId,
            'reference' => $reference,
            'amount' => $chargeRequest->amount,
            'currency' => $chargeRequest->currency,
            'status' => PaymentStatus::PENDING,
            'description' => $chargeRequest->description,
            'customer_name' => $chargeRequest->customer?->name,
            'customer_email' => $chargeRequest->customer?->email,
            'customer_phone' => $chargeRequest->customer?->phone,
            'customer_ip' => $chargeRequest->customer?->ipAddress,
            'billing_address' => $chargeRequest->customer?->billingAddress?->toArray(),
            'shipping_address' => $chargeRequest->customer?->shippingAddress?->toArray(),
            'metadata' => $chargeRequest->metadata,
        ]);

        event(new PaymentCreated($payment));
        event(new PaymentProcessing($payment));

        try {
            // 2. Delegate to Gateway Driver (outside DB lock)
            $response = $driver->charge($chargeRequest);

            $eventToDispatch = null;

            // 3. Record Transaction Ledger Entry & update Payment atomically under row lock
            DB::transaction(function () use ($payment, $chargeRequest, $response, &$eventToDispatch): void {
                $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

                PaymentTransaction::create([
                    'payment_id' => $lockedPayment->id,
                    'type' => TransactionType::CHARGE,
                    'gateway_reference' => $response->transactionId,
                    'amount' => $chargeRequest->amount,
                    'currency' => $chargeRequest->currency,
                    'status' => $response->status->value,
                    'payload' => $response->raw,
                    'error_message' => $response->errorMessage,
                ]);

                $alreadySettled = in_array($lockedPayment->status, [
                    PaymentStatus::PAID,
                    PaymentStatus::PARTIALLY_REFUNDED,
                    PaymentStatus::REFUNDED,
                ], true);

                if ($alreadySettled) {
                    return;
                }

                if ($response->status === PaymentStatus::PAID) {
                    $lockedPayment->markAsPaid($response->transactionId, $response->raw);
                    $eventToDispatch = new PaymentSucceeded($lockedPayment->fresh() ?? $lockedPayment, $response);
                } elseif ($response->status === PaymentStatus::AUTHORIZED) {
                    $lockedPayment->update([
                        'status' => PaymentStatus::AUTHORIZED,
                        'gateway_transaction_id' => $response->transactionId ?? $lockedPayment->gateway_transaction_id,
                        'raw_response' => array_merge($lockedPayment->raw_response ?? [], $response->raw),
                    ]);
                } elseif ($response->isFailed()) {
                    $lockedPayment->markAsFailed($response->errorMessage ?? 'Payment failed', $response->transactionId, $response->raw);
                    $eventToDispatch = new PaymentFailed($lockedPayment->fresh() ?? $lockedPayment, $response);
                } else {
                    // Pending, Processing, Cancelled, or Action Required
                    $lockedPayment->update([
                        'status' => $response->status,
                        'gateway_transaction_id' => $response->transactionId ?? $lockedPayment->gateway_transaction_id,
                        'raw_response' => array_merge($lockedPayment->raw_response ?? [], $response->raw),
                    ]);
                }
            });

            if ($eventToDispatch !== null) {
                event($eventToDispatch);
            }

            return $response;
        } catch (\Throwable $e) {
            $dispatchFailed = false;
            $failedPayment = $payment;

            DB::transaction(function () use ($payment, $chargeRequest, $e, &$dispatchFailed, &$failedPayment): void {
                $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->first();
                if (! $lockedPayment) {
                    return;
                }

                $alreadySettled = in_array($lockedPayment->status, [
                    PaymentStatus::PAID,
                    PaymentStatus::PARTIALLY_REFUNDED,
                    PaymentStatus::REFUNDED,
                ], true);

                PaymentTransaction::create([
                    'payment_id' => $lockedPayment->id,
                    'type' => TransactionType::CHARGE,
                    'amount' => $chargeRequest->amount,
                    'currency' => $chargeRequest->currency,
                    'status' => PaymentStatus::FAILED->value,
                    'error_message' => $e->getMessage(),
                ]);

                if (! $alreadySettled) {
                    $lockedPayment->markAsFailed($e->getMessage());
                    $failedPayment = $lockedPayment->fresh() ?? $lockedPayment;
                    $dispatchFailed = true;
                }
            });

            if ($dispatchFailed) {
                event(new PaymentFailed($failedPayment));
            }

            if ($e instanceof PaymentException) {
                throw $e;
            }

            throw new PaymentException("Payment charge failed: {$e->getMessage()}", 'CHARGE_FAILED', [
                'payment_id' => $payment->id,
                'reference' => $reference,
            ], 0, $e);
        }
    }

    /**
     * Process a refund for a previously paid transaction using a pending-reservation pattern
     * so external gateway HTTP calls never hold a database row lock.
     */
    public function refund(Payment|string $payment, float $amount, ?string $reason = null): RefundResponse
    {
        if (! is_finite($amount)) {
            throw new PaymentException('Refund amount must be a valid positive number.', 'INVALID_REFUND_AMOUNT');
        }

        $refundMinor = Payment::toMinorUnits($amount);
        if ($refundMinor <= 0) {
            throw new PaymentException('Refund amount must be greater than zero.', 'INVALID_REFUND_AMOUNT');
        }

        $normalizedAmount = Payment::fromMinorUnits($refundMinor);

        // Phase 1: Atomically lock, validate remaining capacity, and reserve a pending refund ledger row
        [$paymentId, $driver, $refundRequest, $pendingTx] = DB::transaction(function () use ($payment, $normalizedAmount, $refundMinor, $reason): array {
            $lockedPayment = is_string($payment)
                ? Payment::where('reference', $payment)->orWhere('uuid', $payment)->lockForUpdate()->firstOrFail()
                : Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($lockedPayment->status, [PaymentStatus::PAID, PaymentStatus::PARTIALLY_REFUNDED], true)) {
                throw new PaymentException("Cannot refund a payment with status [{$lockedPayment->status->value}].");
            }

            $remainingMinor = $lockedPayment->getRemainingRefundableMinorUnits();
            if ($refundMinor > $remainingMinor) {
                $remainingAmount = Payment::fromMinorUnits($remainingMinor);
                throw new PaymentException("Refund amount ({$normalizedAmount}) exceeds remaining refundable amount ({$remainingAmount}).");
            }

            $driver = $this->gateway($lockedPayment->gateway);

            if (! $driver instanceof RefundableGatewayInterface) {
                throw UnsupportedOperationException::forOperation($lockedPayment->gateway, 'refund');
            }

            $pendingTx = PaymentTransaction::create([
                'payment_id' => $lockedPayment->id,
                'type' => TransactionType::REFUND,
                'amount' => $normalizedAmount,
                'currency' => $lockedPayment->currency,
                'status' => 'pending',
            ]);

            $refundRequest = RefundRequest::make($lockedPayment->gateway_transaction_id ?: $lockedPayment->reference, $normalizedAmount)
                ->withCurrency($lockedPayment->currency)
                ->withReason($reason ?? 'requested_by_customer')
                ->withMetadata(['payment_reference' => $lockedPayment->reference])
                ->withIdempotencyKey("refund_{$lockedPayment->reference}_{$pendingTx->id}");

            return [$lockedPayment->id, $driver, $refundRequest, $pendingTx];
        });

        // Phase 2: Execute external gateway HTTP request outside any DB transaction/lock
        try {
            $response = $driver->refund($refundRequest);
        } catch (\Throwable $e) {
            $pendingTx->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            if ($e instanceof PaymentException) {
                throw $e;
            }

            throw new PaymentException("Payment refund failed: {$e->getMessage()}", 'REFUND_FAILED', [
                'payment_id' => $paymentId,
                'transaction_id' => $pendingTx->id,
            ], 0, $e);
        }

        // Phase 3: Finalize pending refund transaction and synchronize payment status atomically
        $updatedPayment = DB::transaction(function () use ($paymentId, $pendingTx, $response): Payment {
            $lockedPayment = Payment::whereKey($paymentId)->lockForUpdate()->firstOrFail();

            $pendingTx->update([
                'gateway_reference' => $response->refundId,
                'status' => $response->isSuccessful ? 'success' : 'failed',
                'payload' => $response->raw,
                'error_message' => $response->errorMessage,
            ]);

            if ($response->isSuccessful) {
                $lockedPayment->syncRefundStatus();
            }

            return $lockedPayment->fresh() ?? $lockedPayment;
        });

        // Phase 4: Dispatch domain event only after DB commit succeeds
        if ($response->isSuccessful) {
            event(new PaymentRefunded($updatedPayment, $normalizedAmount, $response));
        }

        return $response;
    }

    /**
     * Authorize funds without capturing them immediately.
     */
    public function authorize(PaymentChargeRequest $request, ?string $gateway = null): PaymentResponse
    {
        $driver = $this->gateway($gateway);

        if (! $driver->isAvailable()) {
            throw new PaymentException("Payment gateway [{$driver->getId()}] is not available.", 'GATEWAY_UNAVAILABLE');
        }

        if (! is_finite($request->amount) || Payment::toMinorUnits($request->amount) <= 0) {
            throw new PaymentException('Payment amount must be greater than zero.', 'INVALID_AMOUNT');
        }

        $supportedCurrencies = array_map('strtoupper', $driver->getSupportedCurrencies());
        if (! empty($supportedCurrencies) && ! in_array(strtoupper($request->currency), $supportedCurrencies, true)) {
            throw new PaymentException("Currency [{$request->currency}] is not supported by gateway [{$driver->getId()}].", 'UNSUPPORTED_CURRENCY');
        }

        if (! $driver instanceof AuthorizableGatewayInterface) {
            throw UnsupportedOperationException::forOperation($driver->getId(), 'authorize');
        }

        $reference = $request->reference ?: 'AUTH-'.strtoupper(Str::random(12));
        $authRequest = $request->reference ? $request : $request->withReference($reference);

        $payment = Payment::create([
            'uuid' => (string) Str::uuid(),
            'payable_type' => $authRequest->payable ? get_class($authRequest->payable) : null,
            'payable_id' => $authRequest->payable?->getKey(),
            'gateway' => $driver->getId(),
            'reference' => $reference,
            'amount' => $authRequest->amount,
            'currency' => $authRequest->currency,
            'status' => PaymentStatus::PENDING,
            'description' => $authRequest->description,
            'customer_name' => $authRequest->customer?->name,
            'customer_email' => $authRequest->customer?->email,
            'customer_phone' => $authRequest->customer?->phone,
            'customer_ip' => $authRequest->customer?->ipAddress,
            'billing_address' => $authRequest->customer?->billingAddress?->toArray(),
            'shipping_address' => $authRequest->customer?->shippingAddress?->toArray(),
            'metadata' => $authRequest->metadata,
        ]);

        event(new PaymentCreated($payment));
        event(new PaymentProcessing($payment));

        try {
            $response = $driver->authorize($authRequest);

            $eventToDispatch = null;

            DB::transaction(function () use ($payment, $authRequest, $response, &$eventToDispatch): void {
                $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

                PaymentTransaction::create([
                    'payment_id' => $lockedPayment->id,
                    'type' => TransactionType::AUTHORIZE,
                    'gateway_reference' => $response->transactionId,
                    'amount' => $authRequest->amount,
                    'currency' => $authRequest->currency,
                    'status' => $response->status->value,
                    'payload' => $response->raw,
                    'error_message' => $response->errorMessage,
                ]);

                if ($response->isFailed()) {
                    $lockedPayment->markAsFailed($response->errorMessage ?? 'Authorization failed', $response->transactionId, $response->raw);
                    $eventToDispatch = new PaymentFailed($lockedPayment->fresh() ?? $lockedPayment, $response);
                } elseif ($response->status === PaymentStatus::PAID) {
                    $lockedPayment->markAsPaid($response->transactionId, $response->raw);
                    $eventToDispatch = new PaymentSucceeded($lockedPayment->fresh() ?? $lockedPayment, $response);
                } else {
                    $lockedPayment->update([
                        'status' => $response->status,
                        'gateway_transaction_id' => $response->transactionId ?? $lockedPayment->gateway_transaction_id,
                        'raw_response' => array_merge($lockedPayment->raw_response ?? [], $response->raw),
                    ]);
                }
            });

            if ($eventToDispatch !== null) {
                event($eventToDispatch);
            }

            return $response;
        } catch (\Throwable $e) {
            DB::transaction(function () use ($payment, $authRequest, $e): void {
                $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->first();
                if (! $lockedPayment) {
                    return;
                }

                PaymentTransaction::create([
                    'payment_id' => $lockedPayment->id,
                    'type' => TransactionType::AUTHORIZE,
                    'amount' => $authRequest->amount,
                    'currency' => $authRequest->currency,
                    'status' => PaymentStatus::FAILED->value,
                    'error_message' => $e->getMessage(),
                ]);

                $lockedPayment->markAsFailed($e->getMessage());
            });

            event(new PaymentFailed($payment->fresh() ?? $payment));

            if ($e instanceof PaymentException) {
                throw $e;
            }

            throw new PaymentException("Payment authorization failed: {$e->getMessage()}", 'AUTHORIZE_FAILED', [
                'payment_id' => $payment->id,
                'reference' => $reference,
            ], 0, $e);
        }
    }

    /**
     * Capture previously authorized payment safely without holding DB locks across network calls.
     */
    public function capture(Payment|string $payment, ?float $amount = null): PaymentResponse
    {
        if ($amount !== null && (! is_finite($amount) || Payment::toMinorUnits($amount) <= 0)) {
            throw new PaymentException('Capture amount must be greater than zero.', 'INVALID_CAPTURE_AMOUNT');
        }

        // Phase 1: Lock, validate, and mark PROCESSING to prevent concurrent double-capture
        [$paymentId, $driver, $gatewayTxId, $captureAmount, $captureMinor, $authorizedMinor, $currency] = DB::transaction(function () use ($payment, $amount): array {
            $lockedPayment = is_string($payment)
                ? Payment::where('reference', $payment)->orWhere('uuid', $payment)->lockForUpdate()->firstOrFail()
                : Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedPayment->status !== PaymentStatus::AUTHORIZED) {
                throw new PaymentException('Only payments with status [authorized] can be captured.');
            }

            if (empty($lockedPayment->gateway_transaction_id)) {
                throw new PaymentException('Authorized payment is missing a gateway transaction ID.', 'MISSING_TRANSACTION_ID');
            }

            $authorizedMinor = Payment::toMinorUnits($lockedPayment->amount);
            $captureMinor = $amount !== null ? Payment::toMinorUnits($amount) : $authorizedMinor;

            if ($captureMinor > $authorizedMinor) {
                $authorizedFormatted = Payment::fromMinorUnits($authorizedMinor);
                $captureFormatted = Payment::fromMinorUnits($captureMinor);
                throw new PaymentException("Capture amount ({$captureFormatted}) exceeds authorized amount ({$authorizedFormatted}).", 'INVALID_CAPTURE_AMOUNT');
            }

            $driver = $this->gateway($lockedPayment->gateway);

            if (! $driver instanceof AuthorizableGatewayInterface) {
                throw UnsupportedOperationException::forOperation($lockedPayment->gateway, 'capture');
            }

            $lockedPayment->update(['status' => PaymentStatus::PROCESSING]);

            return [
                $lockedPayment->id,
                $driver,
                $lockedPayment->gateway_transaction_id,
                Payment::fromMinorUnits($captureMinor),
                $captureMinor,
                $authorizedMinor,
                $lockedPayment->currency,
            ];
        });

        // Phase 2: Execute external capture outside DB lock
        try {
            $response = $driver->capture($gatewayTxId, $captureAmount);
        } catch (\Throwable $e) {
            DB::transaction(function () use ($paymentId, $captureAmount, $currency, $e): void {
                $lockedPayment = Payment::whereKey($paymentId)->lockForUpdate()->first();
                if (! $lockedPayment) {
                    return;
                }

                PaymentTransaction::create([
                    'payment_id' => $lockedPayment->id,
                    'type' => TransactionType::CAPTURE,
                    'amount' => $captureAmount,
                    'currency' => $currency,
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                ]);

                if ($lockedPayment->status === PaymentStatus::PROCESSING) {
                    $lockedPayment->update([
                        'status' => PaymentStatus::AUTHORIZED,
                        'error_message' => $e->getMessage(),
                    ]);
                }
            });

            if ($e instanceof PaymentException) {
                throw $e;
            }

            throw new PaymentException("Payment capture failed: {$e->getMessage()}", 'CAPTURE_FAILED', [
                'payment_id' => $paymentId,
            ], 0, $e);
        }

        // Phase 3: Finalize capture status under lock
        $eventToDispatch = null;

        DB::transaction(function () use ($paymentId, $response, $captureAmount, $captureMinor, $authorizedMinor, $currency, &$eventToDispatch): void {
            $lockedPayment = Payment::whereKey($paymentId)->lockForUpdate()->firstOrFail();

            $captured = $response->status === PaymentStatus::PAID;

            PaymentTransaction::create([
                'payment_id' => $lockedPayment->id,
                'type' => TransactionType::CAPTURE,
                'gateway_reference' => $response->transactionId,
                'amount' => $captureAmount,
                'currency' => $currency,
                'status' => $captured ? 'success' : 'failed',
                'payload' => $response->raw,
                'error_message' => $response->errorMessage,
            ]);

            if ($captured) {
                if ($captureMinor < $authorizedMinor) {
                    $lockedPayment->update(['amount' => $captureAmount]);
                }

                $lockedPayment->markAsPaid($response->transactionId, $response->raw);
                $eventToDispatch = new PaymentSucceeded($lockedPayment->fresh() ?? $lockedPayment, $response);
            } elseif ($lockedPayment->status === PaymentStatus::PROCESSING) {
                $lockedPayment->update([
                    'status' => $response->status === PaymentStatus::CANCELLED ? PaymentStatus::CANCELLED : PaymentStatus::AUTHORIZED,
                    'error_message' => $response->errorMessage,
                    'raw_response' => array_merge($lockedPayment->raw_response ?? [], $response->raw),
                ]);
            }
        });

        if ($eventToDispatch !== null) {
            event($eventToDispatch);
        }

        return $response;
    }

    /**
     * Void/cancel a previously authorized payment before capture.
     */
    public function void(Payment|string $payment): PaymentResponse
    {
        [$paymentId, $driver, $gatewayTxId, $amount, $currency] = DB::transaction(function () use ($payment): array {
            $lockedPayment = is_string($payment)
                ? Payment::where('reference', $payment)->orWhere('uuid', $payment)->lockForUpdate()->firstOrFail()
                : Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedPayment->status !== PaymentStatus::AUTHORIZED) {
                throw new PaymentException('Only payments with status [authorized] can be voided.');
            }

            if (empty($lockedPayment->gateway_transaction_id)) {
                throw new PaymentException('Authorized payment is missing a gateway transaction ID.', 'MISSING_TRANSACTION_ID');
            }

            $driver = $this->gateway($lockedPayment->gateway);

            if (! $driver instanceof AuthorizableGatewayInterface) {
                throw UnsupportedOperationException::forOperation($lockedPayment->gateway, 'void');
            }

            $lockedPayment->update(['status' => PaymentStatus::PROCESSING]);

            return [
                $lockedPayment->id,
                $driver,
                $lockedPayment->gateway_transaction_id,
                (float) $lockedPayment->amount,
                $lockedPayment->currency,
            ];
        });

        try {
            $response = $driver->void($gatewayTxId);
        } catch (\Throwable $e) {
            DB::transaction(function () use ($paymentId, $amount, $currency, $e): void {
                $lockedPayment = Payment::whereKey($paymentId)->lockForUpdate()->first();
                if (! $lockedPayment) {
                    return;
                }

                PaymentTransaction::create([
                    'payment_id' => $lockedPayment->id,
                    'type' => TransactionType::VOID,
                    'amount' => $amount,
                    'currency' => $currency,
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                ]);

                if ($lockedPayment->status === PaymentStatus::PROCESSING) {
                    $lockedPayment->update([
                        'status' => PaymentStatus::AUTHORIZED,
                        'error_message' => $e->getMessage(),
                    ]);
                }
            });

            if ($e instanceof PaymentException) {
                throw $e;
            }

            throw new PaymentException("Payment void failed: {$e->getMessage()}", 'VOID_FAILED', [
                'payment_id' => $paymentId,
            ], 0, $e);
        }

        DB::transaction(function () use ($paymentId, $response, $amount, $currency): void {
            $lockedPayment = Payment::whereKey($paymentId)->lockForUpdate()->firstOrFail();

            $voided = $response->status === PaymentStatus::CANCELLED || ! $response->isFailed();

            PaymentTransaction::create([
                'payment_id' => $lockedPayment->id,
                'type' => TransactionType::VOID,
                'gateway_reference' => $response->transactionId,
                'amount' => $amount,
                'currency' => $currency,
                'status' => $voided ? 'success' : 'failed',
                'payload' => $response->raw,
                'error_message' => $response->errorMessage,
            ]);

            if ($voided) {
                $lockedPayment->update([
                    'status' => PaymentStatus::CANCELLED,
                    'raw_response' => array_merge($lockedPayment->raw_response ?? [], $response->raw),
                ]);
            } elseif ($lockedPayment->status === PaymentStatus::PROCESSING) {
                $lockedPayment->update([
                    'status' => PaymentStatus::AUTHORIZED,
                    'error_message' => $response->errorMessage,
                    'raw_response' => array_merge($lockedPayment->raw_response ?? [], $response->raw),
                ]);
            }
        });

        return $response;
    }

    /**
     * Manually mark a pending payment (e.g. bank transfer) as paid with full row locking,
     * transaction ledger entry, and PaymentSucceeded event dispatch.
     *
     * @param  array<string, mixed>  $meta
     */
    public function markAsPaidManually(Payment|string $payment, ?string $transactionReference = null, array $meta = []): Payment
    {
        $updatedPayment = DB::transaction(function () use ($payment, $transactionReference, $meta): Payment {
            $lockedPayment = is_string($payment)
                ? Payment::where('reference', $payment)->orWhere('uuid', $payment)->lockForUpdate()->firstOrFail()
                : Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($lockedPayment->status, [PaymentStatus::PENDING, PaymentStatus::ACTION_REQUIRED], true)) {
                throw new PaymentException(
                    "Only pending or action-required payments can be marked as paid manually (current status: [{$lockedPayment->status->value}]).",
                    'INVALID_STATUS_TRANSITION'
                );
            }

            $manualRef = $transactionReference !== null && trim($transactionReference) !== ''
                ? trim($transactionReference)
                : 'manual_'.Str::random(12);

            $payload = array_merge(['source' => 'manual_admin'], $meta);

            PaymentTransaction::create([
                'payment_id' => $lockedPayment->id,
                'type' => TransactionType::CHARGE,
                'gateway_reference' => $manualRef,
                'amount' => (float) $lockedPayment->amount,
                'currency' => $lockedPayment->currency,
                'status' => PaymentStatus::PAID->value,
                'payload' => $payload,
            ]);

            $lockedPayment->markAsPaid($manualRef, array_merge(['manual_confirmation' => true], $meta));

            return $lockedPayment->fresh() ?? $lockedPayment;
        });

        event(new PaymentSucceeded($updatedPayment));

        return $updatedPayment;
    }

    /**
     * Inquire/verify transaction status with the provider API.
     */
    public function inquire(Payment|string $payment): PaymentResponse
    {
        $payment = is_string($payment)
            ? Payment::where('reference', $payment)->orWhere('uuid', $payment)->firstOrFail()
            : $payment;

        $driver = $this->gateway($payment->gateway);

        if (! $driver instanceof InquirableGatewayInterface) {
            throw UnsupportedOperationException::forOperation($payment->gateway, 'inquire');
        }

        return $driver->inquire($payment->gateway_transaction_id ?: $payment->reference);
    }

    /**
     * Process an incoming webhook for a specific gateway.
     */
    public function handleWebhook(string $gateway, Request $request): WebhookResult
    {
        $driver = $this->gateway($gateway);

        if (! $driver instanceof WebhookGatewayInterface) {
            throw UnsupportedOperationException::forOperation($gateway, 'webhook');
        }

        if (! $driver->verifyWebhook($request)) {
            return WebhookResult::failed('verification_failed', 'Webhook signature verification failed');
        }

        $result = $driver->processWebhook($request);

        $eventId = $result->eventId
            ?? (is_string($result->payload['id'] ?? null) ? $result->payload['id'] : null);

        $eventsToDispatch = [];

        $outcome = DB::transaction(function () use ($gateway, $request, $result, $eventId, &$eventsToDispatch): WebhookResult {
            // Enforce idempotency atomically inside the same transaction as payment updates
            if ($eventId !== null && Schema::hasTable('payment_webhook_events')) {
                $inserted = DB::table('payment_webhook_events')->insertOrIgnore([
                    'gateway' => $gateway,
                    'event_id' => $eventId,
                    'event_type' => $result->eventType,
                    'processed_at' => now(),
                ]);

                if ($inserted === 0) {
                    return WebhookResult::ignored(
                        eventType: $result->eventType,
                        message: "Duplicate webhook event [{$eventId}] already processed",
                        payload: $result->payload,
                        eventId: $eventId,
                    );
                }
            }

            $eventsToDispatch[] = new PaymentWebhookReceived($gateway, $request, $result);

            if (! $result->isHandled || ! $result->newStatus) {
                return $result;
            }

            $payment = null;

            if ($result->paymentReference) {
                $payment = Payment::where('reference', $result->paymentReference)
                    ->where('gateway', $gateway)
                    ->lockForUpdate()
                    ->first();
            }

            if (! $payment && $result->gatewayTransactionId) {
                $payment = Payment::where('gateway_transaction_id', $result->gatewayTransactionId)
                    ->where('gateway', $gateway)
                    ->lockForUpdate()
                    ->first();
            }

            if (! $payment) {
                return $result;
            }

            // Enforce amount and currency integrity before settling a payment as PAID
            if ($result->newStatus === PaymentStatus::PAID) {
                $currencyMismatch = $result->currency !== null
                    && strtoupper($result->currency) !== strtoupper((string) $payment->currency);
                $amountMismatch = $result->amount !== null
                    && Payment::toMinorUnits($result->amount) !== Payment::toMinorUnits($payment->amount);

                if ($currencyMismatch || $amountMismatch) {
                    Log::warning('[Payment] Rejected webhook due to amount or currency mismatch', [
                        'gateway' => $gateway,
                        'payment_id' => $payment->id,
                        'reference' => $payment->reference,
                        'expected_amount' => (float) $payment->amount,
                        'received_amount' => $result->amount,
                        'expected_currency' => $payment->currency,
                        'received_currency' => $result->currency,
                        'event_id' => $eventId,
                    ]);

                    if ($eventId !== null && Schema::hasTable('payment_webhook_events')) {
                        DB::table('payment_webhook_events')
                            ->where('gateway', $gateway)
                            ->where('event_id', $eventId)
                            ->delete();
                    }

                    $eventsToDispatch = [];

                    return WebhookResult::failed(
                        eventType: $result->eventType,
                        errorMessage: 'Webhook amount or currency does not match payment record.',
                        payload: $result->payload,
                        eventId: $eventId,
                    );
                }
            }

            PaymentTransaction::create([
                'payment_id' => $payment->id,
                'type' => TransactionType::WEBHOOK,
                'gateway_reference' => $result->gatewayTransactionId,
                'amount' => $result->amount ?? (float) $payment->amount,
                'currency' => $result->currency ?? $payment->currency,
                'status' => $result->newStatus->value,
                'payload' => $result->payload,
            ]);

            $isSettledOrRefunded = in_array($payment->status, [
                PaymentStatus::PAID,
                PaymentStatus::PARTIALLY_REFUNDED,
                PaymentStatus::REFUNDED,
            ], true);

            if ($result->newStatus === PaymentStatus::PAID && ! $isSettledOrRefunded) {
                $payment->markAsPaid($result->gatewayTransactionId, $result->payload);
                $eventsToDispatch[] = new PaymentSucceeded($payment->fresh() ?? $payment);
            } elseif ($result->newStatus === PaymentStatus::FAILED && ! $isSettledOrRefunded && ! $payment->isFailed()) {
                $payment->markAsFailed($result->message ?? 'Failed via webhook', $result->gatewayTransactionId, $result->payload);
                $eventsToDispatch[] = new PaymentFailed($payment->fresh() ?? $payment);
            } elseif (in_array($result->newStatus, [PaymentStatus::REFUNDED, PaymentStatus::PARTIALLY_REFUNDED], true)
                && in_array($payment->status, [PaymentStatus::PAID, PaymentStatus::PARTIALLY_REFUNDED], true)) {
                $currencyMismatch = $result->currency !== null
                    && strtoupper($result->currency) !== strtoupper((string) $payment->currency);

                if ($currencyMismatch) {
                    Log::warning('[Payment] Rejected refund webhook due to currency mismatch', [
                        'gateway' => $gateway,
                        'payment_id' => $payment->id,
                        'reference' => $payment->reference,
                        'expected_currency' => $payment->currency,
                        'received_currency' => $result->currency,
                        'event_id' => $eventId,
                    ]);

                    if ($eventId !== null && Schema::hasTable('payment_webhook_events')) {
                        DB::table('payment_webhook_events')
                            ->where('gateway', $gateway)
                            ->where('event_id', $eventId)
                            ->delete();
                    }

                    $eventsToDispatch = [];

                    return WebhookResult::failed(
                        eventType: $result->eventType,
                        errorMessage: 'Webhook refund currency does not match payment record.',
                        payload: $result->payload,
                        eventId: $eventId,
                    );
                }

                $paymentMinor = Payment::toMinorUnits($payment->amount);
                $recordedMinor = $payment->getRefundedMinorUnits();
                $targetRefundedMinor = $result->amount !== null
                    ? min($paymentMinor, max(0, Payment::toMinorUnits($result->amount)))
                    : ($result->newStatus === PaymentStatus::REFUNDED ? $paymentMinor : $recordedMinor);

                $deltaMinor = $targetRefundedMinor - $recordedMinor;

                if ($deltaMinor > 0) {
                    $deltaAmount = Payment::fromMinorUnits($deltaMinor);

                    PaymentTransaction::create([
                        'payment_id' => $payment->id,
                        'type' => TransactionType::REFUND,
                        'gateway_reference' => $result->gatewayTransactionId,
                        'amount' => $deltaAmount,
                        'currency' => $payment->currency,
                        'status' => 'success',
                        'payload' => $result->payload,
                    ]);

                    $payment->syncRefundStatus();
                    $eventsToDispatch[] = new PaymentRefunded($payment->fresh() ?? $payment, $deltaAmount);
                }
            } elseif (! $isSettledOrRefunded) {
                $payment->update(['status' => $result->newStatus]);
            }

            return $result;
        });

        foreach ($eventsToDispatch as $evt) {
            event($evt);
        }

        return $outcome;
    }
}
