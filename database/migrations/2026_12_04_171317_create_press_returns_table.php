<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Printed rims an outside press sends back, with the waste their printing took when a colour is ticked (four colour
 * 3%, single colour 2%).
 * A return can also be written in Younus ka khata for the loading back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('press_returns', function (Blueprint $table) {
            $table->id();
            $table->string('press_name', 120)->index();
            $table->date('returned_on');
            $table->string('book_name', 150)->nullable();
            $table->string('form_numbers', 80)->nullable();
            $table->decimal('rims', 10, 2);
            $table->string('colour', 20)->nullable();
            $table->decimal('waste_percent', 5, 2)->default(0);
            $table->decimal('waste_rims', 10, 2)->default(0);
            $table->foreignId('rim_loading_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('press_returns');
    }
};
