<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeviceTrustMigrationAnchors extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_dt_legacy_snapshots')) {
            Schema::create('v2_dt_legacy_snapshots', function (Blueprint $t) {
                $t->unsignedBigInteger('user_id')->primary();
                $t->unsignedBigInteger('created_at');
            });
        }
        if (!Schema::hasTable('v2_dt_legacy_anchors')) {
            Schema::create('v2_dt_legacy_anchors', function (Blueprint $t) {
                $t->unsignedBigInteger('user_id');
                $t->string('device_id', 64);
                $t->unsignedBigInteger('binding_row');
                $t->unsignedBigInteger('profile_row');
                $t->string('public_key', 44);
                $t->unsignedBigInteger('revoked_at')->nullable();
                $t->primary(['user_id', 'device_id']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_dt_legacy_anchors');
        Schema::dropIfExists('v2_dt_legacy_snapshots');
    }
}
