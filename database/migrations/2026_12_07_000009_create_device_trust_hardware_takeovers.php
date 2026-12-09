<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeviceTrustHardwareTakeovers extends Migration
{
    public function up()
    {
        // One row per accepted takeover of a client-reported Windows identity by another install.
        if (!Schema::hasTable('v2_dt_hw_takeovers')) {
            Schema::create('v2_dt_hw_takeovers', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->char('device_id', 68);
                $t->char('install_id', 64);
                $t->unsignedBigInteger('taken_at');
                $t->index(['device_id', 'taken_at']);
            });
        }
        // Set when a takeover was refused because the cap was reached. Kept for admin inspection.
        if (!Schema::hasTable('v2_dt_hw_conflicts')) {
            Schema::create('v2_dt_hw_conflicts', function (Blueprint $t) {
                $t->char('device_id', 68)->primary();
                $t->unsignedBigInteger('first_refused_at');
                $t->unsignedBigInteger('last_refused_at');
                $t->unsignedInteger('refusal_count')->default(0);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_dt_hw_conflicts');
        Schema::dropIfExists('v2_dt_hw_takeovers');
    }
}
