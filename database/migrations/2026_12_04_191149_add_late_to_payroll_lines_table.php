<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The month's total late time on each salary line, and the days the manager marks absent for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->unsignedInteger('late_minutes')->default(0)->after('overtime_amount');
            $table->decimal('late_absent_days', 5, 2)->default(0)->after('late_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->dropColumn(['late_minutes', 'late_absent_days']);
        });
    }
};
