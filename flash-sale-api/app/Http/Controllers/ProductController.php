<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class ProductController extends Controller
{
    public function show(string $id): JsonResponse
    {
        $cacheKey = 'product_' . $id;

        $product = Cache::remember($cacheKey, 60, function () use ($id) {
            return Product::find($id);
        });

        if (!$product) {
            return response()->json(['message' => 'Product not found'], 404);
        }

        // Calculate available stock by subtracting quantity from active holds
        // This needs to be done carefully to avoid N+1 queries and ensure accuracy
        $availableStock = $product->stock - $product->holds()->whereNull('used_at')->sum('qty');

        return response()->json([
            'id' => $product->id,
            'name' => $product->name,
            'price' => $product->price,
            'available_stock' => max(0, $availableStock),
        ]);
    }
}
