<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class CreateDeviceTrustSourceEvents extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_dt_source_events')) {
            Schema::create('v2_dt_source_events', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('node_id');
                $t->char('sample_id', 36);
                $t->char('payload_sha256', 64);
                $t->unsignedBigInteger('credential_id');
                $t->unsignedInteger('generation');
                $t->unsignedBigInteger('started_at');
                $t->unsignedBigInteger('ended_at');
                $t->char('source_tag', 64);
                $t->string('region', 15)->nullable();
                $t->unsignedBigInteger('received_at')->index();
                $t->unique(['node_id', 'sample_id'], 'dt_source_receipt');
                $t->index(['credential_id', 'generation', 'started_at'], 'dt_source_window');
            });
        }
        if (!Schema::hasTable('v2_dt_source_incidents')) {
            Schema::create('v2_dt_source_incidents', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('credential_id');
                $t->unsignedInteger('generation');
                $t->unsignedInteger('new_generation');
                $t->char('install_id', 64);
                $t->string('reason', 40);
                $t->string('region_a', 15);
                $t->string('region_b', 15);
                $t->unsignedInteger('overlap_seconds');
                $t->unsignedBigInteger('started_at');
                $t->unsignedBigInteger('occurred_at')->index();
                $t->unsignedBigInteger('hold_until')->nullable();
                $t->unique(['credential_id', 'generation'], 'dt_source_once');
                $t->index(['install_id', 'occurred_at'], 'dt_source_by_install');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_dt_source_incidents');
        Schema::dropIfExists('v2_dt_source_events');
    }
}
