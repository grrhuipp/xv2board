<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeviceTrustRestrictions extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_dt_restriction_events')) {
            Schema::create('v2_dt_restriction_events', function (Blueprint $table) {
                $table->char('install_id', 64);
                $table->unsignedInteger('revision');
                $table->boolean('restricted');
                $table->unsignedBigInteger('expires_at')->nullable();
                $table->string('reason', 300);
                $table->unsignedBigInteger('admin_id');
                $table->unsignedBigInteger('created_at');
                $table->primary(['install_id', 'revision']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_dt_restriction_events');
    }
}
