<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Overtime hours the manager typed on the salaries sheet, kept when the month is worked out again, beside the
 * hours the attendance adds up to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->decimal('counted_overtime_hours', 8, 2)->nullable()->after('overtime_hours');
            $table->boolean('overtime_overridden')->default(false)->after('counted_overtime_hours');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->dropColumn(['counted_overtime_hours', 'overtime_overridden']);
        });
    }
};
