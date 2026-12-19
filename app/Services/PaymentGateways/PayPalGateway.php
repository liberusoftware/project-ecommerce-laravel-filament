<?php

declare(strict_types=1);

namespace App\Services\PaymentGateways;

use App\Interfaces\PaymentGatewayInterface;
use Liberu\Payment\Core\Services\PaymentOrchestrator;

/**
 * Unavailable until liberusoftware/payment-paypal confirms captures and refunds with PayPal:
 * the installed adapter reports success without calling PayPal.
 */
class PayPalGateway implements PaymentGatewayInterface
{
    public const UNAVAILABLE = 'PayPal is unavailable: this integration cannot yet verify payments with PayPal.';

    public function __construct(private readonly PaymentOrchestrator $orchestrator) {}

    public function processPayment(float $amount, array $paymentDetails): array
    {
        return ['success' => false, 'unavailable' => true, 'error' => self::UNAVAILABLE];
    }

    public function refundPayment(string $transactionId, float $amount): array
    {
        return ['success' => false, 'unavailable' => true, 'error' => 'PayPal refunds are unavailable here: refund this payment in PayPal directly.'];
    }

    public function processSubscription(string $planId, array $subscriptionDetails): array
    {
        return ['success' => false, 'unavailable' => true, 'error' => self::UNAVAILABLE];
    }
}
