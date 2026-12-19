<?php

namespace Tests\Fixtures\Payments;

use BadMethodCallException;
use Liberu\Payment\Contracts\Contracts\PaymentCaptureAndRefundContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentIntentServiceContract;
use Liberu\Payment\Contracts\DTOs\CancelPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\CapturePaymentCommand;
use Liberu\Payment\Contracts\DTOs\ConfirmPaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\ConnectionHealthDto;
use Liberu\Payment\Contracts\DTOs\CreatePaymentIntentCommand;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\DTOs\PaymentCapabilityDescriptorDto;
use Liberu\Payment\Contracts\DTOs\PaymentCaptureResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentIntentResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentRefundResultDto;
use Liberu\Payment\Contracts\DTOs\PaymentVoidResultDto;
use Liberu\Payment\Contracts\DTOs\RefundPaymentCommand;
use Liberu\Payment\Contracts\DTOs\VoidPaymentCommand;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState;

/** A provider adapter that records each call and reports success unless $reply says otherwise. */
final class FakePaymentAdapter implements PaymentCaptureAndRefundContract, PaymentGatewayAdapterContract, PaymentIntentServiceContract
{
    /** @var list<array{method: string, currency: string, amount: int}> */
    public array $calls = [];

    /** @var array{state?: PaymentLifecycleState, amount?: MoneyAmount, id?: string} */
    public array $reply = [];

    public function __construct(private readonly string $provider) {}

    public function providerKey(): string
    {
        return $this->provider;
    }

    public function descriptor(): PaymentCapabilityDescriptorDto
    {
        return new PaymentCapabilityDescriptorDto($this->provider, ucfirst($this->provider), []);
    }

    public function testConnection(MerchantAccountContextDto $account): ConnectionHealthDto
    {
        return new ConnectionHealthDto($this->provider, true, 'ok');
    }

    public function createIntent(CreatePaymentIntentCommand $command): PaymentIntentResultDto
    {
        $this->record('createIntent', $command->amount);

        return new PaymentIntentResultDto(
            providerKey: $this->provider,
            providerIntentId: $this->reply['id'] ?? 'ch_1',
            state: $this->reply['state'] ?? PaymentLifecycleState::Captured,
            amount: $this->reply['amount'] ?? $command->amount,
        );
    }

    public function capture(CapturePaymentCommand $command): PaymentCaptureResultDto
    {
        $amount = $command->amount ?? new MoneyAmount(0, 'USD');
        $this->record('capture', $amount);

        return new PaymentCaptureResultDto(
            providerKey: $this->provider,
            providerIntentId: $command->providerIntentId,
            providerCaptureId: 'CAPTURE999',
            state: PaymentLifecycleState::Captured,
            capturedAmount: $amount,
        );
    }

    public function refund(RefundPaymentCommand $command): PaymentRefundResultDto
    {
        $this->record('refund', $command->amount);

        return new PaymentRefundResultDto(
            providerKey: $this->provider,
            providerReference: $command->providerReference,
            providerRefundId: 're_1',
            state: PaymentLifecycleState::Refunded,
            refundedAmount: $command->amount,
        );
    }

    public function confirmIntent(ConfirmPaymentIntentCommand $command): PaymentIntentResultDto
    {
        throw new BadMethodCallException('Not used in tests.');
    }

    public function cancelIntent(CancelPaymentIntentCommand $command): PaymentIntentResultDto
    {
        throw new BadMethodCallException('Not used in tests.');
    }

    public function voidAuthorization(VoidPaymentCommand $command): PaymentVoidResultDto
    {
        throw new BadMethodCallException('Not used in tests.');
    }

    private function record(string $method, MoneyAmount $amount): void
    {
        $this->calls[] = ['method' => $method, 'currency' => strtolower($amount->currency), 'amount' => $amount->amountMinor];
    }
}
