<?php

namespace App\Http\Controllers;

use App\Events\ProductStockUpdated;
use App\Models\IdempotencyKey;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PaymentWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $request->validate([
            'order_id' => 'required|integer|exists:orders,id',
            'status' => 'required|in:success,failed',
            'idempotency_key' => 'required|string',
        ]);

        $orderId = $request->input('order_id');
        $paymentStatus = $request->input('status');
        $idempotencyKey = $request->input('idempotency_key');

        // Check for idempotency
        $idempotencyRecord = IdempotencyKey::where('idempotency_key', $idempotencyKey)->first();

        if ($idempotencyRecord) {
            Log::info('Duplicate payment webhook received', ['idempotency_key' => $idempotencyKey, 'order_id' => $orderId]);
            return response()->json(json_decode($idempotencyRecord->response), 200);
        }

        $response = null;
        DB::transaction(function () use ($orderId, $paymentStatus, $idempotencyKey, &$response) {
            $order = Order::lockForUpdate()->find($orderId);

            if (!$order) {
                // This handles out-of-order safety: if order not found, wait or retry gracefully.
                // For simplicity here, we'll return a 404, but in a real system, a retry mechanism
                // (e.g., dispatching a job to re-process after a delay) would be better.
                Log::warning('Payment webhook for non-existent order', ['order_id' => $orderId, 'idempotency_key' => $idempotencyKey]);
                throw ValidationException::withMessages([
                    'order_id' => ['Order not found. It might not have been created yet.'],
                ])->status(404);
            }

            if ($order->status !== 'pending') {
                Log::info('Payment webhook for already processed order', ['order_id' => $orderId, 'current_status' => $order->status]);
                $response = response()->json(['message' => 'Order already processed'], 200);
                return; // Already processed, no state change
            }

            if ($paymentStatus === 'success') {
                $order->update(['status' => 'paid']);
                $response = response()->json(['message' => 'Order paid successfully', 'order_id' => $order->id, 'status' => $order->status], 200);
            } elseif ($paymentStatus === 'failed') {
                $order->update(['status' => 'failed']);
                // Release the hold's stock back
                if ($order->hold && is_null($order->hold->used_at)) { // Ensure hold exists and hasn't been explicitly used
                    $order->hold->delete(); // Or mark as released
                    event(new ProductStockUpdated($order->product_id));
                }
                $response = response()->json(['message' => 'Order payment failed', 'order_id' => $order->id, 'status' => $order->status], 200);
            }

            // Store idempotency key and response
            IdempotencyKey::create([
                'idempotency_key' => $idempotencyKey,
                'response' => json_encode($response->getData()),
            ]);
        });

        return $response;
    }
}
