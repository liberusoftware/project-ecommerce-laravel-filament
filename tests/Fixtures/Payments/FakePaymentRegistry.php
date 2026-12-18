<?php

namespace Tests\Fixtures\Payments;

use Liberu\Payment\Contracts\Contracts\PaymentGatewayAdapterContract;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;

/** A registry holding one adapter; counts how often the adapter is resolved. */
final class FakePaymentRegistry implements PaymentGatewayRegistryContract
{
    public int $resolved = 0;

    public function __construct(private readonly PaymentGatewayAdapterContract $adapter) {}

    public function register(PaymentGatewayAdapterContract $adapter): void {}

    public function has(string $providerKey): bool
    {
        return $providerKey === $this->adapter->providerKey();
    }

    public function resolve(string $providerKey): PaymentGatewayAdapterContract
    {
        $this->resolved++;

        return $this->adapter;
    }

    public function all(): array
    {
        return [$this->adapter->providerKey() => $this->adapter];
    }
}
