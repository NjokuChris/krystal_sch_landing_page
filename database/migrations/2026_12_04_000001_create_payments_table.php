<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->string('reference')->unique();
            $table->string('provider'); // paystack, flutterwave, bank_transfer, pay_later
            $table->string('provider_reference')->nullable()->index();
            $table->string('plan'); // standard, premium, enterprise
            $table->string('billing_cycle'); // termly, yearly
            $table->unsignedInteger('student_count')->default(100);
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('currency', 10)->default('NGN');
            $table->string('status')->default('pending')->index(); // pending, pending_verification, unpaid, paid, failed, cancelled
            $table->string('channel')->nullable();
            $table->string('description')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('metadata')->nullable();
            $table->json('gateway_response')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
