<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->foreignId('pricing_plan_id')->constrained('pricing_plans')->restrictOnDelete();
            $table->string('market_code', 2);
            $table->string('provider', 32)->default('sandbox');
            $table->string('status', 32)->default('pending')->index();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('idempotency_key', 255)->nullable()->index();
            $table->string('refund_status', 32)->nullable()->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('market_code')->references('code')->on('markets')->restrictOnDelete();
            $table->index(['user_id', 'status']);
        });

        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);
            $table->string('event_id', 128);
            $table->char('payload_hash', 64);
            $table->string('status', 32)->default('processed');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payment_transactions');
    }
};
