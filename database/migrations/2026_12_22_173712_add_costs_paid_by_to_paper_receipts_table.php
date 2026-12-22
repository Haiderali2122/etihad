<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who pays a truck's rent and labour: the manager off his cash, or Younus ka khata.
     */
    public function up(): void
    {
        Schema::table('paper_receipts', function (Blueprint $table) {
            $table->string('costs_paid_by', 20)->nullable()->after('labour_rate');
        });

        // Trucks already sent to the khata keep saying so.
        DB::table('paper_receipts')->whereIn('id', DB::table('rim_loadings')->whereNotNull('paper_receipt_id')->select('paper_receipt_id'))
            ->where('slip_no', 'not like', 'YK-%')->update(['costs_paid_by' => 'khata']);
    }

    public function down(): void
    {
        Schema::table('paper_receipts', function (Blueprint $table) {
            $table->dropColumn('costs_paid_by');
        });
    }
};
