<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('Inventory_Movements', function (Blueprint $table) {
            $table->integer('previous_qty')->nullable();
            $table->integer('adjusted_qty')->nullable();
            $table->integer('new_qty')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('Inventory_Movements', fn (Blueprint $table) =>
            $table->dropColumn(['previous_qty', 'adjusted_qty', 'new_qty']));
    }
};
