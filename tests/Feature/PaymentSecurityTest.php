<?php

namespace Tests\Feature;

use App\Exceptions\InvalidOrderTransitionException;
use App\Interfaces\PaymentGatewayInterface;
use App\Jobs\DispatchDropshippingOrder;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\PaymentGateways\PayPalGateway;
use App\Services\PaymentGateways\StripeGateway;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Invalid, forged, repeated or unfinished payments never produce a paid, fulfilled or downloadable order. */
class PaymentSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake();
    }

    /** Binds a gateway that records each call and answers with $result. */
    private function gatewaySpy(string $gateway, Closure $result): object
    {
        $spy = new class($result) implements PaymentGatewayInterface
        {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function __construct(private Closure $result) {}

            public function processPayment(float $amount, array $paymentDetails): array
            {
                $this->calls[] = $paymentDetails;

                return ($this->result)();
            }

            public function processSubscription(string $planId, array $subscriptionDetails): array
            {
                return ['success' => true];
            }

            public function refundPayment(string $transactionId, float $amount): array
            {
                return ['success' => true];
            }
        };

        $this->app->instance($gateway, $spy);

        return $spy;
    }

    private function pendingOrder(array $attributes = []): Order
    {
        return Order::create($attributes + ['customer_email' => 'buyer@example.com', 'total_amount' => 25, 'status' => Order::STATUS_PENDING]);
    }

    private function downloadableProduct(): Product
    {
        return Product::factory()->create(['price' => 25, 'inventory_count' => 5, 'is_downloadable' => true, 'track_inventory' => true]);
    }

    private function cartFor(Product $product): array
    {
        return [$product->id => ['quantity' => 1, 'price' => (float) $product->price, 'is_downloadable' => true, 'name' => $product->name]];
    }

    private function assertNoPaidOrders(): void
    {
        $this->assertSame(0, Order::withoutGlobalScopes()->where('status', Order::STATUS_PAID)->count());
        $this->assertSame(0, Order::withoutGlobalScopes()->where('payment_status', 'paid')->count());
    }

    public function test_a_forged_paypal_confirmation_at_checkout_never_pays_an_order(): void
    {
        $paypal = $this->gatewaySpy(PayPalGateway::class, fn () => ['success' => true, 'transaction_id' => 'FORGED']);
        $product = $this->downloadableProduct();

        $this->withStoredCart($this->cartFor($product))->post(route('checkout.process'), [
            'email' => 'buyer@example.com',
            'country' => 'US',
            'payment_method' => 'paypal',
            'paypal_payment_id' => 'ATTACKER-SUPPLIED-ID',
        ]);

        $this->assertSame([], $paypal->calls, 'An unverified gateway must never be asked to confirm a payment.');
        $this->assertNoPaidOrders();
        $this->assertSame(5, $product->fresh()->inventory_count);
        Queue::assertNotPushed(DispatchDropshippingOrder::class);
    }

    public function test_a_declined_stripe_charge_leaves_a_failed_order_with_no_downloads(): void
    {
        $this->gatewaySpy(StripeGateway::class, fn () => ['success' => false, 'error' => 'card_declined']);
        $product = $this->downloadableProduct();

        $this->withStoredCart($this->cartFor($product))->post(route('checkout.process'), [
            'email' => 'buyer@example.com',
            'country' => 'US',
            'payment_method' => 'stripe',
            'stripeToken' => 'tok_chargeDeclined',
        ]);

        $order = Order::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(Order::STATUS_FAILED, $order->status);
        $this->assertSame('failed', $order->payment_status);
        $this->assertNull($order->items()->first()->download_link);
        $this->assertNoPaidOrders();
        Queue::assertNotPushed(DispatchDropshippingOrder::class);
    }

    public function test_graphql_checkout_refuses_unverified_paypal(): void
    {
        $paypal = $this->gatewaySpy(PayPalGateway::class, fn () => ['success' => true, 'transaction_id' => 'FORGED']);
        Sanctum::actingAs($user = User::factory()->create());
        $product = $this->downloadableProduct();
        CartItem::create(['user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => $product->price, 'session_id' => 'api']);

        $response = $this->postJson('/api/graphql', [
            'query' => 'mutation($input: CheckoutInput!) { checkout(input: $input) { id status } }',
            'variables' => ['input' => ['country' => 'US', 'paymentMethod' => 'paypal', 'stripeToken' => 'FORGED']],
        ])->json();

        $this->assertNotEmpty($response['errors'] ?? []);
        $this->assertSame([], $paypal->calls);
        $this->assertNoPaidOrders();
    }

    public function test_the_paypal_payment_endpoint_reports_paypal_unavailable(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson(route('paypal.payment.create'), ['paymentMethodId' => 'ATTACKER-SUPPLIED-ID', 'amount' => 49.99])
            ->assertStatus(503)
            ->assertJson(['success' => false]);
    }

    public function test_capture_refuses_an_unverified_gateway_without_calling_it(): void
    {
        $paypal = $this->gatewaySpy(PayPalGateway::class, fn () => ['success' => true, 'transaction_id' => 'FORGED']);
        $order = $this->pendingOrder();

        $result = app(CheckoutService::class)->capturePayment($order, 'paypal', ['payment_id' => 'FORGED']);

        $this->assertFalse($result['success']);
        $this->assertSame([], $paypal->calls);
        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        $this->assertNull($order->fresh()->transaction_id);
    }

    public function test_an_order_is_charged_only_once(): void
    {
        $stripe = $this->gatewaySpy(StripeGateway::class, fn () => ['success' => true, 'transaction_id' => 'pi_1']);
        $order = $this->pendingOrder();
        $checkout = app(CheckoutService::class);

        $first = $checkout->capturePayment($order, 'stripe', ['token' => 'tok_visa']);
        $second = $checkout->capturePayment($order->fresh(), 'stripe', ['token' => 'tok_visa']);

        $this->assertTrue($first['success']);
        $this->assertFalse($second['success']);
        $this->assertSame('This order is not awaiting payment.', $second['error']);
        $this->assertCount(1, $stripe->calls);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function ordersNotAwaitingPayment(): array
    {
        return [
            'already paid' => [['status' => Order::STATUS_PAID, 'payment_status' => 'paid']],
            'already failed' => [['status' => Order::STATUS_FAILED, 'payment_status' => 'failed']],
            'already charged' => [['transaction_id' => 'pi_existing']],
            'charge in flight' => [['payment_status' => 'processing']],
        ];
    }

    #[DataProvider('ordersNotAwaitingPayment')]
    public function test_capture_refuses_an_order_that_is_not_awaiting_payment(array $attributes): void
    {
        $stripe = $this->gatewaySpy(StripeGateway::class, fn () => ['success' => true, 'transaction_id' => 'pi_1']);
        $order = $this->pendingOrder($attributes);

        $result = app(CheckoutService::class)->capturePayment($order, 'stripe', ['token' => 'tok_visa']);

        $this->assertFalse($result['success']);
        $this->assertSame([], $stripe->calls);
    }

    public function test_the_client_cannot_choose_the_order_or_idempotency_key(): void
    {
        $stripe = $this->gatewaySpy(StripeGateway::class, fn () => ['success' => true, 'transaction_id' => 'pi_1']);
        $order = $this->pendingOrder();

        app(CheckoutService::class)->capturePayment($order, 'stripe', [
            'token' => 'tok_visa',
            'order_id' => 999999,
            'idempotency_key' => 'attacker-key',
        ]);

        $this->assertSame($order->id, $stripe->calls[0]['order_id']);
        $this->assertSame('ecommerce-order-'.$order->id.'-charge', $stripe->calls[0]['idempotency_key']);
    }

    public function test_a_gateway_error_is_a_failed_payment(): void
    {
        $this->gatewaySpy(StripeGateway::class, fn () => throw new RuntimeException('Stripe is down'));
        $order = $this->pendingOrder();

        $result = app(CheckoutService::class)->capturePayment($order, 'stripe', ['token' => 'tok_visa']);

        $this->assertFalse($result['success']);
        $this->assertSame('The payment could not be processed.', $result['error']);
        $this->assertNoPaidOrders();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unpaidOrders(): array
    {
        return [
            'pending' => [[]],
            'failed' => [['status' => Order::STATUS_FAILED, 'payment_status' => 'failed']],
            'charge in flight' => [['payment_status' => 'processing']],
        ];
    }

    #[DataProvider('unpaidOrders')]
    public function test_an_unpaid_order_gets_no_downloads_and_no_fulfilment(array $attributes): void
    {
        $order = $this->pendingOrder($attributes);
        $item = $order->items()->create(['product_id' => $this->downloadableProduct()->id, 'quantity' => 1, 'price' => 25]);
        $checkout = app(CheckoutService::class);

        $checkout->grantDownloads($order);

        $this->assertNull($item->fresh()->download_link);
        $this->assertFalse($checkout->queueFulfilment($order));
        $this->assertFalse($checkout->queueDropship($order, 'dropxl'));
        Queue::assertNotPushed(DispatchDropshippingOrder::class);
        $this->assertNull($order->fresh()->supplier_id);
    }

    public function test_a_stale_copy_of_an_order_cannot_pay_it_twice(): void
    {
        $order = $this->pendingOrder();
        $stale = Order::find($order->id);

        $order->transitionTo(Order::STATUS_PAID, notes: 'checkout');

        try {
            $stale->transitionTo(Order::STATUS_PAID, notes: 'webhook');
            $this->fail('A second paid transition was allowed.');
        } catch (InvalidOrderTransitionException) {
            // expected: the current status is re-read under a lock
        }

        $this->assertSame(1, $order->statusHistory()->where('to_status', Order::STATUS_PAID)->count());
    }
}
