<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->index(['gateway', 'gateway_transaction_id'], 'payments_gateway_tx_idx');
            });
        }

        if (Schema::hasTable('payment_transactions')) {
            Schema::table('payment_transactions', function (Blueprint $table) {
                $table->index(['payment_id', 'type', 'status'], 'payment_tx_payment_type_status_idx');
            });
        }

        if (Schema::hasTable('payment_webhook_events')) {
            Schema::table('payment_webhook_events', function (Blueprint $table) {
                $table->index('processed_at', 'payment_webhook_events_processed_at_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropIndex('payments_gateway_tx_idx');
            });
        }

        if (Schema::hasTable('payment_transactions')) {
            Schema::table('payment_transactions', function (Blueprint $table) {
                $table->dropIndex('payment_tx_payment_type_status_idx');
            });
        }

        if (Schema::hasTable('payment_webhook_events')) {
            Schema::table('payment_webhook_events', function (Blueprint $table) {
                $table->dropIndex('payment_webhook_events_processed_at_idx');
            });
        }
    }
};
