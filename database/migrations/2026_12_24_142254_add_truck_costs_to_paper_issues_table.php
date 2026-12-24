<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Paper issued can carry a truck's rent and the labour for its rims, paid by the manager or in Younus ka khata.
     */
    public function up(): void
    {
        Schema::table('paper_issues', function (Blueprint $table) {
            $table->unsignedInteger('truck_rent')->nullable()->after('wastage_percent');
            $table->decimal('labour_rate', 10, 2)->nullable()->after('truck_rent');
            $table->string('costs_paid_by', 20)->nullable()->after('labour_rate');
        });
        Schema::table('rim_loadings', function (Blueprint $table) {
            $table->foreignId('paper_issue_id')->nullable()->after('paper_receipt_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rim_loadings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paper_issue_id');
        });
        Schema::table('paper_issues', function (Blueprint $table) {
            $table->dropColumn(['truck_rent', 'labour_rate', 'costs_paid_by']);
        });
    }
};
