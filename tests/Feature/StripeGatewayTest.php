<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Store;
use App\Services\ChannelResolver;
use App\Services\PaymentGateways\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Liberu\Payment\Contracts\Contracts\PaymentCaptureAndRefundContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Contracts\Contracts\PaymentIntentServiceContract;
use Liberu\Payment\Contracts\DTOs\CancelPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\CapturePaymentCommand;
use Liberu\Payment\Contracts\DTOs\ConfirmPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\CreatePaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;
use Liberu\Payment\Contracts\DTOs\PaymentCaptureResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentIntentResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentRefundResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentVoidResultDto;
use Liberu\Payment\Contracts\DTOs\RefundPaymentCommand;
use Liberu\Payment\Contracts\DTOs\VoidPaymentCommand;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;
use Liberu\Payment\Core\Services\PaymentOrchestrator;
use Stripe\StripeClient;
use Tests\TestCase;

/** Stripe is charged in the store's currency, in whole minor units, with the configured key. */
class StripeGatewayTest extends TestCase
{
    use RefreshDatabase;

    private \ArrayObject $calls;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calls = new \ArrayObject;
        $calls = $this->calls;

        $adapter = new class($calls) implements PaymentCaptureAndRefundContract, PaymentGatewayAdapterContract, PaymentIntentServiceContract
        {
            public function __construct(private readonly \ArrayObject $calls) {}

            public function providerKey(): string
            {
                return 'stripe';
            }

            public function descriptor(): PaymentCapabilityDescriptorDto
            {
                return new PaymentCapabilityDescriptorDto('stripe', 'Stripe', []);
            }

            public function test_connection(MerchantAccountContextDto $account): ConnectionHealthDto
            {
                return new ConnectionHealthDto('stripe', true, 'ok');
            }

            public function createIntent(CreatePaymentIntentCommand $command): PaymentIntentResultDto
            {
                $this->calls[] = [
                    'currency' => strtolower($command->amount->currency),
                    'amount' => $command->amount->amountMinor,
                ];

                return new PaymentIntentResultDto(
                    providerKey: 'stripe',
                    providerIntentId: 'ch_1',
                    state: PaymentLifecycleState::Captured,
                    amount: $command->amount,
                );
            }

            public function confirmIntent(ConfirmPaymentIntentCommand $command): PaymentIntentResultDto
            {
                throw new \BadMethodCallException('Not used in test.');
            }

            public function cancelIntent(CancelPaymentIntentCommand $command): PaymentIntentResultDto
            {
                throw new \BadMethodCallException('Not used in test.');
            }

            public function capture(CapturePaymentCommand $command): PaymentCaptureResultDto
            {
                throw new \BadMethodCallException('Not used in test.');
            }

            public function voidAuthorization(VoidPaymentCommand $command): PaymentVoidResultDto
            {
                throw new \BadMethodCallException('Not used in test.');
            }

            public function refund(RefundPaymentCommand $command): PaymentRefundResultDto
            {
                $this->calls[] = [
                    'currency' => strtolower($command->amount->currency),
                    'amount' => $command->amount->amountMinor,
                ];

                return new PaymentRefundResultDto(
                    providerKey: 'stripe',
                    providerReference: $command->providerReference,
                    providerRefundId: 're_1',
                    state: PaymentLifecycleState::Refunded,
                    refundedAmount: $command->amount,
                );
            }
        };

        $registry = new class($adapter) implements PaymentGatewayRegistryContract
        {
            public function __construct(private readonly PaymentGatewayAdapterContract $adapter) {}

            public function register(PaymentGatewayAdapterContract $adapter): void {}

            public function has(string $providerKey): bool
            {
                return $providerKey === 'stripe';
            }

            public function resolve(string $providerKey): PaymentGatewayAdapterContract
            {
                return $this->adapter;
            }

            public function all(): array
            {
                return ['stripe' => $this->adapter];
            }
        };

        $this->app->bind(StripeGateway::class, fn () => new StripeGateway(new PaymentOrchestrator($registry)));
    }

    public function test_a_charge_is_in_the_store_currency_and_whole_minor_units(): void
    {
        Store::query()->update(['currency_code' => 'GBP']);
        request()->attributes->set(ChannelResolver::ATTRIBUTE, Channel::firstOrFail());

        $result = app(StripeGateway::class)->processPayment(19.99, ['token' => 'tok_visa']);

        $this->assertTrue($result['success']);
        $this->assertSame('gbp', $this->calls[0]['currency']);
        $this->assertSame(1999, $this->calls[0]['amount']);
    }

    public function test_refunds_are_whole_minor_units(): void
    {
        app(StripeGateway::class)->refundPayment('ch_1', 0.29);

        $this->assertSame(29, $this->calls[0]['amount']);
    }

    public function test_the_container_builds_the_client_with_the_configured_secret(): void
    {
        $this->app->forgetInstance(StripeClient::class);
        $this->app->bind(StripeClient::class, fn () => new StripeClient(config('services.stripe.secret')));
        config(['services.stripe.secret' => 'sk_test_configured']);

        $this->assertSame('sk_test_configured', app(StripeClient::class)->getApiKey());
    }
}
