<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('Rider_Bonus_Settings', function (Blueprint $table) {
            $table->unsignedInteger('cap_qty')->nullable();
        });
        Schema::table('Delivery_Trips', function (Blueprint $table) {
            $table->unsignedInteger('bonus_cap_qty')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('Delivery_Trips', function (Blueprint $table) {
            $table->dropColumn('bonus_cap_qty');
        });
        Schema::table('Rider_Bonus_Settings', function (Blueprint $table) {
            $table->dropColumn('cap_qty');
        });
    }
};
