<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bills from outside presses and offices: printing (rate per colour × colours × rims) and outer office work
 * (formas × rate × thousands of books, plus pinning, and the books sent on to the board office), and the money paid or advanced to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outside_bills', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->unsignedInteger('bill_no');
            $table->date('billed_on');
            $table->string('press_name', 150);
            $table->string('book_name', 150);
            $table->string('form_numbers', 80)->nullable();
            $table->string('colour', 40)->nullable();
            $table->unsignedTinyInteger('colours')->nullable();
            $table->decimal('rate', 10, 2);
            $table->decimal('rims', 10, 2)->nullable();
            $table->decimal('forms', 8, 3)->nullable();
            $table->decimal('books', 10, 3)->nullable();
            $table->decimal('pinning_rate', 10, 2)->nullable();
            $table->unsignedInteger('amount');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['kind', 'bill_no']);
            $table->index('press_name');
        });

        // Books an outer office sent on to the board office, entered with a bill or on their own later.
        Schema::create('outside_board_sends', function (Blueprint $table) {
            $table->id();
            $table->string('press_name', 150);
            $table->string('book_name', 150);
            $table->date('sent_on');
            $table->unsignedInteger('books');
            $table->foreignId('outside_bill_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('press_name');
        });

        Schema::create('outside_press_payments', function (Blueprint $table) {
            $table->id();
            $table->string('press_name', 150);
            $table->string('kind', 20);
            $table->date('paid_on');
            $table->unsignedInteger('amount');
            $table->json('bill_ids')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('press_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outside_press_payments');
        Schema::dropIfExists('outside_board_sends');
        Schema::dropIfExists('outside_bills');
    }
};
