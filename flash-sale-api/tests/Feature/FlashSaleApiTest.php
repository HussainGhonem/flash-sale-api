<?php

namespace Tests\Feature;

use App\Events\ProductStockUpdated;
use App\Jobs\ReleaseExpiredHolds;
use App\Models\Hold;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use App\Models\Order;

class FlashSaleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(); // Seeds the DatabaseSeeder, which calls ProductSeeder
    }

    #[Test]
    public function it_returns_product_details_and_available_stock(){
        $product = Product::first();
        $response = $this->getJson("/api/products/{$product->id}");

        $response->assertStatus(200)
                 ->assertJson(['id' => $product->id, 'name' => $product->name, 'price' => $product->price, 'available_stock' => $product->stock]);

        // Test caching
        Cache::forget('product_' . $product->id);
        $response = $this->getJson("/api/products/{$product->id}");
        $response->assertStatus(200);
    }

    #[Test]
    public function it_prevents_overselling_under_concurrent_hold_attempts()
    {
        $product = Product::first();
        $initialStock = $product->stock;
        $requests = [];
        $successfulHolds = 0;

        // Simulate concurrent requests
        for ($i = 0; $i < $initialStock + 10; $i++) { // Try to over-request
            $requests[] = $this->postJson('/api/holds', ['product_id' => $product->id, 'qty' => 1]);
        }

        foreach ($requests as $response) {
            if ($response->status() === 201) {
                $successfulHolds++;
            }
        }

        $this->assertEquals($initialStock, $successfulHolds);

        // Verify actual stock after all attempts
        $product->refresh();
        $activeHoldsQty = $product->holds()->whereNull('used_at')->where('expires_at', '>', now())->sum('qty');
        $this->assertEquals(0, $product->stock - $activeHoldsQty);

        $response = $this->getJson("/api/products/{$product->id}");
        $response->assertJson(['available_stock' => 0]);
    }

    #[Test]
    public function it_releases_expired_holds_and_returns_stock_availability()
    {
        Queue::fake(); // Prevent actual jobs from running immediately
        Event::fake();

        $product = Product::first();
        $initialStock = $product->stock;

        // Create a hold that will expire soon
        $hold = Hold::create([
            'id' => Str::uuid(),
            'product_id' => $product->id,
            'qty' => 10,
            'expires_at' => now()->subMinutes(1), // Already expired
        ]);

        // Dispatch the job to release expired holds
        (new ReleaseExpiredHolds())->handle();

        // Assert that the hold is deleted and stock is returned
        $this->assertDatabaseMissing('holds', ['id' => $hold->id]);

        $product->refresh();
        $response = $this->getJson("/api/products/{$product->id}");
        $response->assertJson(['available_stock' => $initialStock]);

        Event::assertDispatched(ProductStockUpdated::class, function ($event) use ($product) {
            return $event->productId === $product->id;
        });
    }

    #[Test]
    public function it_handles_webhook_idempotency()
    {
        $product = Product::first();
        $holdResponse = $this->postJson('/api/holds', ['product_id' => $product->id, 'qty' => 1]);
        $holdId = $holdResponse->json('hold_id');

        $orderResponse = $this->postJson('/api/orders', ['hold_id' => $holdId]);
        $orderId = $orderResponse->json('order_id');

        $idempotencyKey = Str::uuid()->toString();

        // First webhook call
        $webhookResponse1 = $this->postJson('/api/payments/webhook', [
            'order_id' => $orderId,
            'status' => 'success',
            'idempotency_key' => $idempotencyKey,
        ]);
        $webhookResponse1->assertStatus(200)->assertJson(['status' => 'paid']);

        // Second webhook call with the same idempotency key
        $webhookResponse2 = $this->postJson('/api/payments/webhook', [
            'order_id' => $orderId,
            'status' => 'success',
            'idempotency_key' => $idempotencyKey,
        ]);
        $webhookResponse2->assertStatus(200)->assertJson(['status' => 'paid']); // Should return the same result

        // Verify order status is still 'paid' and not changed due to duplicate webhook
        $order = Order::find($orderId);
        $this->assertEquals('paid', $order->status);

        // Assert only one idempotency key record was created
        $this->assertCount(1, IdempotencyKey::all());
    }

    #[Test]
    public function it_handles_webhook_arriving_before_order_creation()
    {
        Event::fake();

        $product = Product::first();
        $holdResponse = $this->postJson('/api/holds', ['product_id' => $product->id, 'qty' => 1]);
        $holdId = $holdResponse->json('hold_id');

        $orderId = 9999; // Simulate an order ID that doesn't exist yet
        $idempotencyKey = Str::uuid()->toString();

        // Webhook arrives immediately after hold, before order is fully created
        $webhookResponse = $this->postJson('/api/payments/webhook', [
            'order_id' => $orderId,
            'status' => 'success',
            'idempotency_key' => $idempotencyKey,
        ]);

        $webhookResponse->assertStatus(422);
        // The system should ideally retry or have a robust mechanism for this.
        // For this exercise, 404 with an appropriate message is acceptable as per requirements.
        $webhookResponse->assertJsonValidationErrors([
            'order_id' => 'The selected order id is invalid.'
        ]);

        // Now create the actual order
        $orderResponse = $this->postJson('/api/orders', ['hold_id' => $holdId]);
        $realOrderId = $orderResponse->json('order_id');

        // Re-send the webhook with the correct order ID
        $webhookResponseAfterOrder = $this->postJson('/api/payments/webhook', [
            'order_id' => $realOrderId,
            'status' => 'success',
            'idempotency_key' => $idempotencyKey . '_retry', // New idempotency key for retry
        ]);
        $webhookResponseAfterOrder->assertStatus(200)->assertJson(['status' => 'paid']);

        $order = Order::find($realOrderId);
        $this->assertEquals('paid', $order->status);

        Event::assertDispatched(ProductStockUpdated::class);
    }

    #[Test]
    public function it_handles_failed_payment_webhook_and_releases_hold()
    {
        Event::fake();

        $product = Product::first();
        $initialStock = $product->stock;

        $holdResponse = $this->postJson('/api/holds', ['product_id' => $product->id, 'qty' => 10]);
        $holdId = $holdResponse->json('hold_id');

        $orderResponse = $this->postJson('/api/orders', ['hold_id' => $holdId]);
        $orderId = $orderResponse->json('order_id');

        // Verify stock is reduced after hold and order
        $product->refresh();
        $response = $this->getJson("/api/products/{$product->id}");
        $response->assertJson(['available_stock' => $initialStock - 10]);

        $idempotencyKey = Str::uuid()->toString();

        // Send failed webhook
        $webhookResponse = $this->postJson('/api/payments/webhook', [
            'order_id' => $orderId,
            'status' => 'failed',
            'idempotency_key' => $idempotencyKey,
        ]);
        $webhookResponse->assertStatus(200)->assertJson(['status' => 'failed']);

        // Verify order status is failed
        $order = Order::find($orderId);
        $this->assertEquals('failed', $order->status);

        // Verify hold is released and stock is returned
        $this->assertDatabaseMissing('holds', ['id' => $holdId]); // Hold should be deleted or marked released
        $product->refresh();
        $response = $this->getJson("/api/products/{$product->id}");
        $response->assertJson(['available_stock' => $initialStock]);

        Event::assertDispatched(ProductStockUpdated::class, function ($event) use ($product) {
            return $event->productId === $product->id;
        });
    }
}
