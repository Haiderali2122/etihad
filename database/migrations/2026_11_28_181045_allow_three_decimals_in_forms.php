<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forms per copy can have three decimals, e.g. 5.875 forms.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['book_formats', 'work_orders', 'contractor_jobs'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->decimal('forms', 8, 3)->change());
        }
    }

    public function down(): void
    {
        foreach (['book_formats', 'work_orders', 'contractor_jobs'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->decimal('forms', 6, 2)->change());
        }
    }
};
