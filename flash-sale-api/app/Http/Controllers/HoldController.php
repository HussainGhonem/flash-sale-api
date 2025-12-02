<?php

namespace App\Http\Controllers;

use App\Events\ProductStockUpdated;
use App\Models\Hold;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HoldController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'qty' => 'required|integer|min:1',
        ]);

        $productId = $request->input('product_id');
        $requestedQty = $request->input('qty');
        $hold = null;

        try {
            DB::transaction(function () use ($productId, $requestedQty, &$hold) {
                $product = Product::lockForUpdate()->find($productId);

                if (!$product) {
                    throw ValidationException::withMessages([
                        'product_id' => ['Product not found'],
                    ]);
                }

                // Calculate currently held stock that is not expired
                $activeHoldsQty = $product->holds()->whereNull('used_at')->where('expires_at', '>', now())->sum('qty');
                $availableStock = $product->stock - $activeHoldsQty;

                if ($requestedQty > $availableStock) {
                    throw ValidationException::withMessages([
                        'qty' => ['Requested quantity exceeds available stock'],
                    ])->status(409); // Conflict
                }

                $hold = Hold::create([
                    'id' => Str::uuid(),
                    'product_id' => $productId,
                    'qty' => $requestedQty,
                    'expires_at' => now()->addMinutes(2),
                ]);

                Log::info('Hold created successfully', [
                    'hold_id' => $hold->id,
                    'product_id' => $productId,
                    'qty' => $requestedQty,
                    'expires_at' => $hold->expires_at,
                ]);

                event(new ProductStockUpdated($productId));
            });
        } catch (ValidationException $e) {
            Log::warning('Hold creation validation failed', [
                'product_id' => $productId,
                'requested_qty' => $requestedQty,
                'errors' => $e->errors(),
            ]);
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], $e->status);
        } catch (\Exception $e) {
            Log::error('Error creating hold', [
                'product_id' => $productId,
                'requested_qty' => $requestedQty,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Failed to create hold'], 500);
        }

        return response()->json([
            'hold_id' => $hold->id,
            'expires_at' => $hold->expires_at,
        ], 201);
    }
}
