<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            Schema::hasTable('passkey_credentials')
            && Schema::hasIndex('passkey_credentials', 'passkey_credentials_authenticatable_type_authenticatable_id_index')
        ) {
            Schema::table('passkey_credentials', function (Blueprint $table): void {
                $table->dropIndex('passkey_credentials_authenticatable_type_authenticatable_id_index');
                $table->index(['authenticatable_type', 'authenticatable_id'], 'passkey_credentials_auth_idx');
            });
        }

        if (
            Schema::hasTable('shipping_core_webhook_inbox')
            && Schema::hasIndex('shipping_core_webhook_inbox', 'shipping_core_webhook_inbox_provider_key_provider_event_id_unique')
        ) {
            Schema::table('shipping_core_webhook_inbox', function (Blueprint $table): void {
                $table->dropUnique('shipping_core_webhook_inbox_provider_key_provider_event_id_unique');
                $table->unique(['provider_key', 'provider_event_id'], 'shipping_core_webhook_inbox_provider_event_uq');
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('passkey_credentials')
            && Schema::hasIndex('passkey_credentials', 'passkey_credentials_auth_idx')
        ) {
            Schema::table('passkey_credentials', function (Blueprint $table): void {
                $table->dropIndex('passkey_credentials_auth_idx');
                $table->index(['authenticatable_type', 'authenticatable_id'], 'passkey_credentials_authenticatable_type_authenticatable_id_index');
            });
        }

        if (
            Schema::hasTable('shipping_core_webhook_inbox')
            && Schema::hasIndex('shipping_core_webhook_inbox', 'shipping_core_webhook_inbox_provider_event_uq')
        ) {
            Schema::table('shipping_core_webhook_inbox', function (Blueprint $table): void {
                $table->dropUnique('shipping_core_webhook_inbox_provider_event_uq');
                $table->unique(['provider_key', 'provider_event_id'], 'shipping_core_webhook_inbox_provider_key_provider_event_id_unique');
            });
        }
    }
};
