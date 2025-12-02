<?php

namespace App\Http\Controllers;

use App\Events\ProductStockUpdated;
use App\Models\Hold;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'hold_id' => 'required|uuid|exists:holds,id',
        ]);

        $holdId = $request->input('hold_id');
        $order = null;

        try {
            DB::transaction(function () use ($holdId, &$order) {
                $hold = Hold::lockForUpdate()->find($holdId);

                if (!$hold) {
                    throw ValidationException::withMessages([
                        'hold_id' => ['Hold not found'],
                    ]);
                }

                if ($hold->expires_at->lte(now())) {
                    throw ValidationException::withMessages([
                        'hold_id' => ['Hold has expired'],
                    ])->status(410); // Gone
                }

                if (!is_null($hold->used_at)) {
                    throw ValidationException::withMessages([
                        'hold_id' => ['Hold has already been used'],
                    ])->status(409); // Conflict
                }

                $order = Order::create([
                    'hold_id' => $hold->id,
                    'product_id' => $hold->product_id,
                    'qty' => $hold->qty,
                    'price' => $hold->product->price, // Store price at time of order
                    'status' => 'pending',
                ]);

                $hold->update(['used_at' => now()]);

                Log::info('Order created successfully', [
                    'order_id' => $order->id,
                    'hold_id' => $hold->id,
                    'product_id' => $hold->product_id,
                    'qty' => $hold->qty,
                    'status' => $order->status,
                ]);

                event(new ProductStockUpdated($hold->product_id));
            });
        } catch (ValidationException $e) {
            Log::warning('Order creation validation failed', [
                'hold_id' => $holdId,
                'errors' => $e->errors(),
            ]);
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], $e->status);
        } catch (\Exception $e) {
            Log::error('Error creating order', [
                'hold_id' => $holdId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Failed to create order'], 500);
        }

        return response()->json([
            'order_id' => $order->id,
            'status' => $order->status,
        ], 201);
    }
}
