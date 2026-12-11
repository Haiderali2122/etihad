<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money given to an inventory supplier from their page: a payment or an advance. It clears their oldest unpaid
 * purchase bills first and anything more is kept as an advance; the parts used on bills are bill payments.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);             // payment or advance
            $table->date('paid_on');
            $table->unsignedInteger('amount');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('bill_payments', function (Blueprint $table) {
            $table->foreignId('supplier_payment_id')->nullable()->after('processor_payment_id')->constrained()->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_payment_id');
        });
        Schema::dropIfExists('supplier_payments');
    }
};
