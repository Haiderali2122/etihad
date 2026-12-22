<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A truck's costs when it is received: its rent, and the labour for unloading its rims (a rate per rim). Either
 * can go into Younus ka khata as a bill to pay him.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paper_receipts', function (Blueprint $table) {
            $table->unsignedInteger('truck_rent')->nullable()->after('truck_no');
            $table->decimal('labour_rate', 10, 2)->nullable()->after('truck_rent');
        });
    }

    public function down(): void
    {
        Schema::table('paper_receipts', function (Blueprint $table) {
            $table->dropColumn(['truck_rent', 'labour_rate']);
        });
    }
};
