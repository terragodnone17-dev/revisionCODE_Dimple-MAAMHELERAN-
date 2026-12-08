<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('Rider_Bonus_Settings', function (Blueprint $table) {
            $table->increments('setting_id');
            $table->unsignedInteger('target_qty');
            $table->unsignedInteger('rate_centavos');
        });

        Schema::table('Delivery_Trips', function (Blueprint $table) {
            $table->string('bonus_date', 10)->nullable();
            $table->unsignedInteger('bonus_target_qty')->nullable();
            $table->unsignedInteger('bonus_rate_centavos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('Delivery_Trips', function (Blueprint $table) {
            $table->dropColumn(['bonus_date', 'bonus_target_qty', 'bonus_rate_centavos']);
        });
        Schema::dropIfExists('Rider_Bonus_Settings');
    }
};
