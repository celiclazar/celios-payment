<?php

namespace Modules\Payment\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Payment\Contracts\RedirectableGatewayInterface;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\TransactionType;
use Modules\Payment\Events\PaymentSucceeded;
use Modules\Payment\Exceptions\GatewayNotFoundException;
use Modules\Payment\Models\Payment as PaymentModel;
use Modules\Payment\Models\PaymentTransaction;
use Modules\Payment\Services\PaymentService;
use Modules\Payment\Support\RedirectUrlValidator;

class PaymentRedirectController extends Controller
{
    public function __construct(
        protected PaymentService $paymentService
    ) {}

    /**
     * Handle customer return from offsite payment gateway.
     */
    public function handleReturn(string $gateway, Request $request): RedirectResponse
    {
        try {
            $driver = $this->paymentService->gateway($gateway);
        } catch (GatewayNotFoundException) {
            abort(404);
        }

        $flashStatus = 'completed';

        if ($driver->isAvailable() && $driver instanceof RedirectableGatewayInterface) {
            $response = $driver->handleReturn($request);

            $flashStatus = match (true) {
                $response->status === PaymentStatus::PAID => 'completed',
                $response->isFailed() => 'failed',
                $response->status === PaymentStatus::CANCELLED => 'cancelled',
                default => 'pending',
            };

            if ($response->reference && $response->status === PaymentStatus::PAID) {
                $succeededPayment = null;

                DB::transaction(function () use ($gateway, $response, &$succeededPayment): void {
                    $payment = PaymentModel::where('reference', $response->reference)
                        ->where('gateway', $gateway)
                        ->lockForUpdate()
                        ->first();

                    if (! $payment || ! in_array($payment->status, [PaymentStatus::PENDING, PaymentStatus::ACTION_REQUIRED], true)) {
                        return;
                    }

                    $currencyMismatch = $response->currency !== null
                        && strtoupper($response->currency) !== strtoupper((string) $payment->currency);
                    $amountMismatch = $response->amount !== null
                        && PaymentModel::toMinorUnits($response->amount) !== PaymentModel::toMinorUnits($payment->amount);

                    if ($currencyMismatch || $amountMismatch) {
                        return;
                    }

                    PaymentTransaction::create([
                        'payment_id' => $payment->id,
                        'type' => TransactionType::CHARGE,
                        'gateway_reference' => $response->transactionId,
                        'amount' => (float) $payment->amount,
                        'currency' => $payment->currency,
                        'status' => PaymentStatus::PAID->value,
                        'payload' => array_merge($response->raw, ['source' => 'redirect_return']),
                    ]);

                    $payment->markAsPaid($response->transactionId, $response->raw);
                    $succeededPayment = $payment->fresh() ?? $payment;
                });

                if ($succeededPayment !== null) {
                    event(new PaymentSucceeded($succeededPayment, $response));
                }
            }
        } else {
            $flashStatus = 'pending';
        }

        $returnUrl = RedirectUrlValidator::resolve($request->query('return_url'));

        return redirect($returnUrl)->with('payment_status', $flashStatus);
    }

    /**
     * Handle customer cancel from offsite payment gateway.
     */
    public function handleCancel(string $gateway, Request $request): RedirectResponse
    {
        try {
            $driver = $this->paymentService->gateway($gateway);
        } catch (GatewayNotFoundException) {
            abort(404);
        }

        $flashStatus = 'cancelled';

        if ($driver->isAvailable() && $driver instanceof RedirectableGatewayInterface) {
            $response = $driver->handleCancel($request);

            if ($response->reference) {
                DB::transaction(function () use ($gateway, $response, &$flashStatus): void {
                    $payment = PaymentModel::where('reference', $response->reference)
                        ->where('gateway', $gateway)
                        ->lockForUpdate()
                        ->first();

                    if (! $payment) {
                        return;
                    }

                    if ($payment->isPaid()) {
                        $flashStatus = 'completed';

                        return;
                    }

                    // Never downgrade an already finalized (PAID / REFUNDED) payment via a cancel redirect
                    if (in_array($payment->status, [PaymentStatus::PENDING, PaymentStatus::ACTION_REQUIRED], true)) {
                        $payment->update(['status' => PaymentStatus::CANCELLED]);
                    }
                });
            }
        }

        $cancelUrl = RedirectUrlValidator::resolve($request->query('cancel_url'));

        return redirect($cancelUrl)->with('payment_status', $flashStatus);
    }
}
