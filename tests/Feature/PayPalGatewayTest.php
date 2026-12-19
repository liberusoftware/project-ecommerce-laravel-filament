<?php

namespace Tests\Feature;

use App\Services\PaymentGateways\PayPalGateway;
use Liberu\Payment\Core\Services\PaymentOrchestrator;
use Tests\Fixtures\Payments\FakePaymentAdapter;
use Tests\Fixtures\Payments\FakePaymentRegistry;
use Tests\TestCase;

/**
 * PayPalGateway stays unavailable until PayPal verification exists. The adapter behind it would
 * report success, so each test also proves the gateway never consults it.
 */
class PayPalGatewayTest extends TestCase
{
    private FakePaymentAdapter $adapter;

    private FakePaymentRegistry $registry;

    private PayPalGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adapter = new FakePaymentAdapter('paypal');
        $this->registry = new FakePaymentRegistry($this->adapter);
        $this->gateway = new PayPalGateway(new PaymentOrchestrator($this->registry));
    }

    private function assertAdapterUntouched(): void
    {
        $this->assertSame(0, $this->registry->resolved, 'The unverified adapter must not be consulted.');
        $this->assertSame([], $this->adapter->calls);
    }

    public function test_a_client_supplied_paypal_id_is_never_reported_as_paid(): void
    {
        $result = $this->gateway->processPayment(50.0, ['payment_id' => 'ATTACKER-SUPPLIED-ID']);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['unavailable']);
        $this->assertArrayNotHasKey('transaction_id', $result);
        $this->assertAdapterUntouched();
    }

    public function test_process_payment_without_an_order_id_is_refused(): void
    {
        $result = $this->gateway->processPayment(50.0, []);

        $this->assertFalse($result['success']);
        $this->assertAdapterUntouched();
    }

    public function test_refunds_are_refused_explicitly(): void
    {
        $result = $this->gateway->refundPayment('CAPTURE999', 12.5);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['unavailable']);
        $this->assertArrayNotHasKey('refund_id', $result);
        $this->assertAdapterUntouched();
    }

    public function test_subscriptions_are_refused_explicitly(): void
    {
        $result = $this->gateway->processSubscription('plan_1', []);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['unavailable']);
        $this->assertAdapterUntouched();
    }
}
