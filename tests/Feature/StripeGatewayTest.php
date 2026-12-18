<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Store;
use App\Services\ChannelResolver;
use App\Services\PaymentGateways\StripeGateway;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;
use Liberu\Payment\Core\Services\PaymentOrchestrator;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\StripeClient;
use Tests\Fixtures\Payments\FakePaymentAdapter;
use Tests\Fixtures\Payments\FakePaymentRegistry;
use Tests\TestCase;

/** Stripe is charged in the store's currency, in whole minor units, with the configured key. */
class StripeGatewayTest extends TestCase
{
    use RefreshDatabase;

    private FakePaymentAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adapter = new FakePaymentAdapter('stripe');
        $registry = new FakePaymentRegistry($this->adapter);

        $this->app->bind(StripeGateway::class, fn () => new StripeGateway(new PaymentOrchestrator($registry)));
    }

    public function test_a_charge_is_in_the_store_currency_and_whole_minor_units(): void
    {
        Store::query()->update(['currency_code' => 'GBP']);
        request()->attributes->set(ChannelResolver::ATTRIBUTE, Channel::firstOrFail());

        $result = app(StripeGateway::class)->processPayment(19.99, ['token' => 'tok_visa']);

        $this->assertTrue($result['success']);
        $this->assertSame('gbp', $this->adapter->calls[0]['currency']);
        $this->assertSame(1999, $this->adapter->calls[0]['amount']);
    }

    public function test_refunds_are_whole_minor_units(): void
    {
        app(StripeGateway::class)->refundPayment('ch_1', 0.29);

        $this->assertSame(29, $this->adapter->calls[0]['amount']);
    }

    public function test_the_container_builds_the_client_with_the_configured_secret(): void
    {
        $this->app->forgetInstance(StripeClient::class);
        $this->app->bind(StripeClient::class, fn () => new StripeClient(config('services.stripe.secret')));
        config(['services.stripe.secret' => 'sk_test_configured']);

        $this->assertSame('sk_test_configured', app(StripeClient::class)->getApiKey());
    }

    /** @return array<string, array{PaymentLifecycleState}> */
    public static function unpaidStates(): array
    {
        return [
            'authorized only' => [PaymentLifecycleState::Authorized],
            'needs 3-D Secure' => [PaymentLifecycleState::RequiresCustomerAction],
            'still processing' => [PaymentLifecycleState::Processing],
            'failed' => [PaymentLifecycleState::Failed],
        ];
    }

    #[DataProvider('unpaidStates')]
    public function test_only_a_captured_payment_counts_as_paid(PaymentLifecycleState $state): void
    {
        $this->adapter->reply['state'] = $state;

        $result = app(StripeGateway::class)->processPayment(10.00, ['token' => 'tok_visa']);

        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('transaction_id', $result);
    }

    public function test_a_capture_for_a_different_amount_is_not_paid(): void
    {
        $this->adapter->reply['amount'] = new MoneyAmount(100, Money::currency());

        $result = app(StripeGateway::class)->processPayment(10.00, ['token' => 'tok_visa']);

        $this->assertFalse($result['success']);
        $this->assertSame('Payment did not match the order total.', $result['error']);
    }

    public function test_a_capture_in_a_different_currency_is_not_paid(): void
    {
        $this->adapter->reply['amount'] = new MoneyAmount(1000, strtoupper(Money::currency()) === 'JPY' ? 'USD' : 'JPY');

        $result = app(StripeGateway::class)->processPayment(10.00, ['token' => 'tok_visa']);

        $this->assertFalse($result['success']);
    }

    public function test_a_capture_without_a_provider_reference_is_not_paid(): void
    {
        $this->adapter->reply['id'] = '';

        $this->assertFalse(app(StripeGateway::class)->processPayment(10.00, ['token' => 'tok_visa'])['success']);
    }
}
