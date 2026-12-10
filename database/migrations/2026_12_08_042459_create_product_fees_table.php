<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('product_fees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('name_en');
            $table->string('name_ta')->nullable();
            $table->enum('calc_type', ['fixed', 'percent']);
            $table->decimal('value', 14, 2);
            $table->decimal('gst_percent', 5, 2)->default(0);
            $table->enum('collect_mode', ['upfront', 'deduct']);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_fees');
    }
};
