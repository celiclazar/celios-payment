<?php

namespace Modules\Payment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Modules\Payment\Exceptions\PaymentException;
use Modules\Payment\Facades\Payment;

class PaymentWebhookController extends Controller
{
    /**
     * Handle incoming webhooks from any payment provider.
     */
    public function handle(string $gateway, Request $request): JsonResponse
    {
        try {
            $result = Payment::handleWebhook($gateway, $request);

            if (! $result->isHandled) {
                Log::warning('[Payment] Webhook rejected', [
                    'gateway' => $gateway,
                    'event' => $result->eventType,
                    'message' => $result->message,
                    'ip' => $request->ip(),
                ]);

                return response()->json([
                    'status' => 'error',
                    'message' => $result->message,
                ], 400);
            }

            return response()->json([
                'status' => 'success',
                'event' => $result->eventType,
                'message' => $result->message,
            ]);
        } catch (PaymentException $e) {
            Log::warning('[Payment] Webhook failed with payment exception', [
                'gateway' => $gateway,
                'error_code' => $e->errorCode,
                'message' => $e->getMessage(),
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            Log::error('[Payment] Unhandled exception while processing webhook', [
                'gateway' => $gateway,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Internal server error while processing webhook',
            ], 500);
        }
    }
}
