<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeviceTrustLegacyDays extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_dt_legacy_days')) {
            Schema::create('v2_dt_legacy_days', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id');
                $table->string('device_id', 64);
                $table->unsignedBigInteger('day_start');
                $table->unsignedTinyInteger('frozen_tier');
                $table->primary(['user_id', 'device_id', 'day_start']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_dt_legacy_days');
    }
}
