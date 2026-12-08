<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeviceRegistrationSettings extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_dt_registration_settings')) {
            Schema::create('v2_dt_registration_settings', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
                $table->unsignedInteger('revision')->default(0);
                $table->string('mode', 16);
                $table->unsignedSmallInteger('max_accounts');
                $table->unsignedInteger('window_minutes');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_dt_registration_settings');
    }
}
