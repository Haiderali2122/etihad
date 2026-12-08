<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which book returned plates were for: known only when the processor sends them back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plate_returns', function (Blueprint $table) {
            $table->string('book_name', 150)->nullable()->after('plates');
        });
    }

    public function down(): void
    {
        Schema::table('plate_returns', function (Blueprint $table) {
            $table->dropColumn('book_name');
        });
    }
};
