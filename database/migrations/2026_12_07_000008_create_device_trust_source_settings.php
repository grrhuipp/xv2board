<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeviceTrustSourceSettings extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_dt_source_settings')) {
            Schema::create('v2_dt_source_settings', function (Blueprint $t) {
                $t->unsignedTinyInteger('id')->primary();
                $t->unsignedInteger('revision')->default(0);
                $t->unsignedTinyInteger('min_overlap_seconds')->nullable();
                $t->unsignedInteger('repeat_window_seconds')->nullable();
                $t->unsignedInteger('hold_seconds')->nullable();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_dt_source_settings');
    }
}
