<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class CreateDeviceRegistrationLimits extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_dt_registration_locks')) {
            Schema::create('v2_dt_registration_locks', function (Blueprint $table) {
                $table->char('site_key', 64);
                $table->char('owner_install_id', 64);
                $table->primary(['site_key', 'owner_install_id']);
            });
        }
        if (!Schema::hasTable('v2_dt_registration_events')) {
            Schema::create('v2_dt_registration_events', function (Blueprint $table) {
                $table->char('site_key', 64);
                $table->unsignedBigInteger('user_id');
                $table->char('nonce', 64);
                $table->char('signer_install_id', 64);
                $table->unsignedBigInteger('registered_at');
                $table->primary(['site_key', 'user_id']);
                $table->unique(['site_key', 'nonce'], 'dt_registration_once');
                $table->index(['site_key', 'signer_install_id', 'registered_at'], 'dt_registration_window');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_dt_registration_events');
        Schema::dropIfExists('v2_dt_registration_locks');
    }
}
