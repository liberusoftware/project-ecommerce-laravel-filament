<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shipping_core_shipments')) {
            Schema::create('shipping_core_shipments', function (Blueprint $table): void {
                $table->id();
                $table->string('tenant_id')->index();
                $table->string('provider_key', 64)->index();
                $table->string('provider_shipment_id')->index();
                $table->string('idempotency_key')->unique();
                $table->string('carrier', 64)->nullable();
                $table->string('service', 128)->nullable();
                $table->string('tracking_number')->nullable()->index();
                $table->string('label_url', 2048)->nullable();
                $table->string('state', 64)->index();
                $table->unsignedBigInteger('amount_minor')->nullable();
                $table->string('currency', 3)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('shipping_core_webhook_inbox')) {
            Schema::create('shipping_core_webhook_inbox', function (Blueprint $table): void {
                $table->id();
                $table->string('provider_key', 64);
                $table->string('provider_event_id');
                $table->string('event_type');
                $table->json('payload');
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();
                $table->unique(['provider_key', 'provider_event_id'], 'shipping_core_webhook_inbox_provider_event_uq');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_core_webhook_inbox');
        Schema::dropIfExists('shipping_core_shipments');
    }
};
