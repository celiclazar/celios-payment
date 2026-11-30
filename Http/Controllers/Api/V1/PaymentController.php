<?php

namespace Modules\Payment\Http\Controllers\Api\V1;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Modules\Payment\DTO\CustomerData;
use Modules\Payment\DTO\PaymentChargeRequest;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Exceptions\GatewayNotFoundException;
use Modules\Payment\Exceptions\PaymentException;
use Modules\Payment\Http\Resources\V1\PaymentGatewayResource;
use Modules\Payment\Http\Resources\V1\PaymentResource;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentGatewayConfig;
use Modules\Payment\Services\PaymentService;
use Modules\Payment\Support\RedirectUrlValidator;

class PaymentController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected PaymentService $paymentService
    ) {}

    /**
     * List active payment gateways.
     */
    public function gateways(): AnonymousResourceCollection
    {
        $gateways = PaymentGatewayConfig::query()
            ->active()
            ->get()
            ->filter(function (PaymentGatewayConfig $gateway): bool {
                try {
                    return $this->paymentService->gateway($gateway->code)->isAvailable();
                } catch (\Throwable) {
                    return false;
                }
            })
            ->values();

        return PaymentGatewayResource::collection($gateways);
    }

    /**
     * Initiate a new payment / checkout session.
     */
    public function checkout(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');

        if (! $user && ! config('payment.api.allow_guest_checkout', false)) {
            return response()->json([
                'message' => 'Authentication is required to initiate payment checkout.',
            ], 401);
        }

        $maxAmount = (float) config('payment.api.max_checkout_amount', 100000);

        $safeRedirectRule = static function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value !== null && ! RedirectUrlValidator::isSafe($value)) {
                $fail("The {$attribute} must be a safe local path or an allowlisted http(s) URL.");
            }
        };

        $validated = $request->validate([
            'amount' => [
                'required',
                'numeric',
                'min:0.01',
                'max:'.$maxAmount,
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    $floatVal = (float) $value;
                    if (! is_finite($floatVal) || abs(($floatVal * 100) - round($floatVal * 100)) > 1e-6) {
                        $fail("The {$attribute} may not have more than 2 decimal places.");
                    }
                },
            ],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'gateway' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:255'],
            'payment_method_token' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'return_url' => ['nullable', 'string', 'max:2048', $safeRedirectRule],
            'cancel_url' => ['nullable', 'string', 'max:2048', $safeRedirectRule],
            'metadata' => ['nullable', 'array', 'max:20'],
            'metadata.*' => ['nullable', 'scalar', 'max:500'],
        ]);

        $currency = strtoupper($validated['currency']);
        $gatewayCode = $validated['gateway'] ?? config('payment.default', 'mock');

        try {
            $driver = $this->paymentService->gateway($gatewayCode);
        } catch (GatewayNotFoundException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        if (! $driver->isAvailable()) {
            return response()->json([
                'message' => "Payment gateway [{$driver->getId()}] is not available.",
            ], 422);
        }

        $supportedCurrencies = array_map('strtoupper', $driver->getSupportedCurrencies());
        if (! empty($supportedCurrencies) && ! in_array($currency, $supportedCurrencies, true)) {
            return response()->json([
                'message' => "Currency [{$currency}] is not supported by gateway [{$driver->getId()}].",
            ], 422);
        }

        $customer = CustomerData::fromArray([
            'name' => $validated['customer_name'] ?? $user?->name,
            'email' => $validated['customer_email'] ?? $user?->email,
            'phone' => $validated['customer_phone'] ?? $user?->phone,
            'ipAddress' => $request->ip(),
        ]);

        $returnUrl = isset($validated['return_url'])
            ? RedirectUrlValidator::resolve($validated['return_url'])
            : null;
        $cancelUrl = isset($validated['cancel_url'])
            ? RedirectUrlValidator::resolve($validated['cancel_url'])
            : null;

        $chargeRequest = PaymentChargeRequest::make(
            round((float) $validated['amount'], 2),
            $currency
        )
            ->withCustomer($customer)
            ->withUrls($returnUrl, $cancelUrl)
            ->withMetadata($validated['metadata'] ?? []);

        if (! empty($validated['description'])) {
            $chargeRequest = $chargeRequest->withDescription($validated['description']);
        }

        if (! empty($validated['payment_method_token'])) {
            $chargeRequest = $chargeRequest->withPaymentMethodToken($validated['payment_method_token']);
        }

        if ($user) {
            $chargeRequest = $chargeRequest->withPayable($user);
        }

        try {
            $response = $this->paymentService->charge($chargeRequest, $validated['gateway'] ?? null);
        } catch (PaymentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        $isSuccess = ! $response->isFailed();

        return response()->json([
            'success' => $isSuccess,
            'status' => $response->status->value,
            'reference' => $response->reference,
            'transaction_id' => $response->transactionId,
            'redirect_url' => $response->redirectUrl,
            'action_type' => $response->actionType?->value,
            'action_data' => $response->actionData,
            'error_message' => $response->errorMessage,
        ], $isSuccess ? 201 : 422);
    }

    /**
     * List payments (Admin).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Payment::class);

        $perPage = min(max($request->integer('per_page', 15), 1), 50);

        $query = Payment::query()->latest('id');

        if ($request->filled('status')) {
            $status = PaymentStatus::tryFrom((string) $request->query('status'));
            if ($status !== null) {
                $query->where('status', $status->value);
            }
        }

        if ($request->filled('gateway')) {
            $query->where('gateway', (string) $request->query('gateway'));
        }

        if ($request->filled('reference')) {
            $query->where('reference', 'like', '%'.(string) $request->query('reference').'%');
        }

        if ($request->filled('customer_email')) {
            $query->where('customer_email', 'like', '%'.(string) $request->query('customer_email').'%');
        }

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', (string) $request->query('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', (string) $request->query('to_date'));
        }

        return PaymentResource::collection($query->paginate($perPage)->withQueryString());
    }

    /**
     * Get payment status and details by UUID or reference (Admin).
     */
    public function show(string $uuidOrReference): PaymentResource
    {
        $payment = Payment::query()
            ->with('transactions')
            ->where('uuid', $uuidOrReference)
            ->orWhere('reference', $uuidOrReference)
            ->firstOrFail();

        $this->authorize('view', $payment);

        return new PaymentResource($payment);
    }

    /**
     * Refund a paid payment (Admin).
     */
    public function refund(Request $request, string $uuidOrReference): JsonResponse
    {
        $payment = Payment::query()
            ->where('uuid', $uuidOrReference)
            ->orWhere('reference', $uuidOrReference)
            ->firstOrFail();

        $this->authorize('update', $payment);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $response = $this->paymentService->refund(
                $payment,
                (float) $validated['amount'],
                $validated['reason'] ?? null
            );
        } catch (PaymentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => $response->isSuccessful,
            'refund_id' => $response->refundId,
            'amount' => $response->amount,
            'error_message' => $response->errorMessage,
        ]);
    }
}
