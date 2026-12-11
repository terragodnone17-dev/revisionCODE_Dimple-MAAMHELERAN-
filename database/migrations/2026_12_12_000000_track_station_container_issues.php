<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('Order_Items', function (Blueprint $table) {
            $table->boolean('issues_station_container')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('Order_Items', function (Blueprint $table) {
            $table->dropColumn('issues_station_container');
        });
    }
};
