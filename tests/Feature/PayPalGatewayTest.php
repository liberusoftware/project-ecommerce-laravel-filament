<?php

namespace Tests\Feature;

use App\Services\PaymentGateways\PayPalGateway;
use Liberu\Payment\Contracts\Contracts\PaymentCaptureAndRefundContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Contracts\DTOs\CapturePaymentCommand;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;
use Liberu\Payment\Contracts\DTOs\PaymentCaptureResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentRefundResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentVoidResultDto;
use Liberu\Payment\Contracts\DTOs\RefundPaymentCommand;
use Liberu\Payment\Contracts\DTOs\VoidPaymentCommand;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;
use Liberu\Payment\Core\Services\PaymentOrchestrator;
use Tests\TestCase;

/**
 * PayPalGateway delegates capture and refund calls through PaymentOrchestrator
 * and maps results onto the PaymentGatewayInterface array shape.
 */
class PayPalGatewayTest extends TestCase
{
    private function gatewayWith(?callable $onCapture = null, ?callable $onRefund = null): PayPalGateway
    {
        $adapter = new class($onCapture, $onRefund) implements PaymentCaptureAndRefundContract, PaymentGatewayAdapterContract
        {
            public function __construct(
                private readonly mixed $onCapture,
                private readonly mixed $onRefund,
            ) {}

            public function providerKey(): string
            {
                return 'paypal';
            }

            public function descriptor(): PaymentCapabilityDescriptorDto
            {
                return new PaymentCapabilityDescriptorDto('paypal', 'PayPal', []);
            }

            public function test_connection(MerchantAccountContextDto $account): ConnectionHealthDto
            {
                return new ConnectionHealthDto('paypal', true, 'ok');
            }

            public function capture(CapturePaymentCommand $command): PaymentCaptureResultDto
            {
                return ($this->onCapture)($command);
            }

            public function voidAuthorization(VoidPaymentCommand $command): PaymentVoidResultDto
            {
                throw new \BadMethodCallException('Not used in test.');
            }

            public function refund(RefundPaymentCommand $command): PaymentRefundResultDto
            {
                return ($this->onRefund)($command);
            }
        };

        $registry = new class($adapter) implements PaymentGatewayRegistryContract
        {
            public function __construct(private readonly PaymentGatewayAdapterContract $adapter) {}

            public function register(PaymentGatewayAdapterContract $adapter): void {}

            public function has(string $providerKey): bool
            {
                return $providerKey === 'paypal';
            }

            public function resolve(string $providerKey): PaymentGatewayAdapterContract
            {
                return $this->adapter;
            }

            public function all(): array
            {
                return ['paypal' => $this->adapter];
            }
        };

        return new PayPalGateway(new PaymentOrchestrator($registry));
    }

    public function test_process_payment_captures_an_approved_order(): void
    {
        $capturedOrderId = null;
        $gateway = $this->gatewayWith(
            onCapture: function (CapturePaymentCommand $command) use (&$capturedOrderId): PaymentCaptureResultDto {
                $capturedOrderId = $command->providerIntentId;

                return new PaymentCaptureResultDto(
                    providerKey: 'paypal',
                    providerIntentId: $command->providerIntentId,
                    providerCaptureId: 'CAPTURE999',
                    state: PaymentLifecycleState::Captured,
                    capturedAmount: $command->amount ?? new MoneyAmount(5000, 'USD'),
                );
            },
        );

        $result = $gateway->processPayment(50.0, ['payment_id' => 'ORDER123']);

        $this->assertTrue($result['success']);
        $this->assertSame('CAPTURE999', $result['transaction_id']);
        $this->assertSame('ORDER123', $capturedOrderId);
    }

    public function test_process_payment_without_an_order_id_fails_without_calling_paypal(): void
    {
        $called = false;
        $gateway = $this->gatewayWith(
            onCapture: function () use (&$called): PaymentCaptureResultDto {
                $called = true;
                throw new \RuntimeException('Should not be called');
            },
        );

        $result = $gateway->processPayment(50.0, []);

        $this->assertFalse($result['success']);
        $this->assertFalse($called);
    }

    public function test_process_payment_reports_failure_on_an_incomplete_capture(): void
    {
        $gateway = $this->gatewayWith(
            onCapture: fn (CapturePaymentCommand $command): PaymentCaptureResultDto => new PaymentCaptureResultDto(
                providerKey: 'paypal',
                providerIntentId: $command->providerIntentId,
                providerCaptureId: 'CAPTURE_FAILED',
                state: PaymentLifecycleState::Failed,
                capturedAmount: $command->amount ?? new MoneyAmount(5000, 'USD'),
            ),
        );

        $result = $gateway->processPayment(50.0, ['payment_id' => 'ORDER123']);

        $this->assertFalse($result['success']);
        $this->assertSame(PaymentLifecycleState::Failed->value, $result['status']);
    }

    public function test_refund_payment_refunds_a_capture(): void
    {
        $refunded = null;
        $gateway = $this->gatewayWith(
            onRefund: function (RefundPaymentCommand $command) use (&$refunded): PaymentRefundResultDto {
                $refunded = $command;

                return new PaymentRefundResultDto(
                    providerKey: 'paypal',
                    providerReference: $command->providerReference,
                    providerRefundId: 'REFUND777',
                    state: PaymentLifecycleState::Refunded,
                    refundedAmount: $command->amount,
                );
            },
        );

        $result = $gateway->refundPayment('CAPTURE999', 12.5);

        $this->assertTrue($result['success']);
        $this->assertSame('REFUND777', $result['refund_id']);
        $this->assertSame('CAPTURE999', $refunded->providerReference);
        $this->assertSame(1250, $refunded->amount->amountMinor);
    }

    public function test_process_payment_wraps_sdk_exceptions_as_a_failure(): void
    {
        $gateway = $this->gatewayWith(
            onCapture: function (): PaymentCaptureResultDto {
                throw new \RuntimeException('PayPal down');
            },
        );

        $result = $gateway->processPayment(50.0, ['payment_id' => 'ORDER123']);

        $this->assertFalse($result['success']);
        $this->assertSame('PayPal down', $result['error']);
    }
}
