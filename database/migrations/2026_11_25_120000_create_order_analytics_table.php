<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persists client-side analytics session identifiers (GA4 client_id, session_id, consent)
 * captured at checkout for server-side Google Analytics Measurement Protocol dispatch.
 *
 * Implements strict one-time dispatch idempotency guards:
 * - `purchase_dispatched_at`: prevents duplicate Purchase events across retried webhooks/callbacks.
 * - `refund_dispatched_at`: prevents duplicate Refund events.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_analytics')) {
            Schema::create('order_analytics', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id')->unique('uq_order_analytics_order_id');
                $table->string('client_id', 64)->nullable();
                $table->string('session_id', 32)->nullable();
                $table->json('consent')->nullable();
                $table->timestamp('purchase_dispatched_at')->nullable();
                $table->unsignedSmallInteger('purchase_response_status')->nullable();
                $table->text('purchase_response_body')->nullable();
                $table->timestamp('refund_dispatched_at')->nullable();
                $table->unsignedSmallInteger('refund_response_status')->nullable();
                $table->text('refund_response_body')->nullable();
                $table->json('refund_dispatched_ids')->nullable();
                $table->timestamps();

                $table->foreign('order_id')
                    ->references('id')
                    ->on('orders')
                    ->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_analytics');
    }
};
