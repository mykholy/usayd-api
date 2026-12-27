<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_plans', function (Blueprint $table) {
            $table->id();
            $table->string('market_code', 2);
            $table->foreignId('program_id')->nullable()->constrained('programs')->nullOnDelete();
            $table->string('code', 64)->unique();
            $table->string('name_ar', 150);
            $table->string('name_en', 150);
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('unit_amount_minor');
            $table->unsignedTinyInteger('fraction_digits');
            $table->unsignedSmallInteger('lessons_per_month');
            $table->string('billing_period', 32)->default('monthly');
            $table->boolean('is_active')->default(false)->index();
            $table->timestamps();

            $table->foreign('market_code')->references('code')->on('markets')->restrictOnDelete();
            $table->index(['market_code', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_plans');
    }
};
