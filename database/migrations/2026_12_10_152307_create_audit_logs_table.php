<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A permanent log of every change to attendance and to the salaries sheet: what changed (old and new value),
 * who changed it and how (typed by hand, read from the machine, a recalculation). It is append-only.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('event', 20);            // created, updated, deleted, recalculated
            $table->string('source', 20);           // hand, machine, shift_move, import, recalculate, finalize, system
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date')->nullable();       // the attendance day, or the salary month
            $table->json('diff');                // {field: [old, new]}
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name')->nullable(); // kept even if the user is later removed
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['subject_type', 'date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
