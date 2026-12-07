<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeviceTrustHardware extends Migration
{
    public function up()
    {
        $this->create('v2_dt_hw_scope', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->char('key_check', 64);
        });
        $this->create('v2_dt_hw_devices', function (Blueprint $t) {
            $t->char('device_id', 68)->primary();
            $t->char('owner_install_id', 64)->unique();
            $t->char('current_install_id', 64)->unique();
            $t->unsignedBigInteger('last_challenge');
        });
        $this->create('v2_dt_hw_keys', function (Blueprint $t) {
            $t->char('install_id', 64)->primary();
            $t->char('device_id', 68)->nullable()->index();
        });
        $this->create('v2_dt_hw_challenges', function (Blueprint $t) {
            $t->bigIncrements('seq');
            $t->char('nonce', 64)->unique();
            $t->unsignedBigInteger('user_id')->index();
            $t->char('install_id', 64);
            $t->string('provider', 64);
            $t->unsignedBigInteger('expires_at');
        });
        $this->create('v2_dt_hw_seats', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->char('owner_install_id', 64);
            $t->unsignedBigInteger('binding_row')->index();
            $t->boolean('revoked')->default(false);
            $t->primary(['user_id','owner_install_id']);
        });
    }

    private function create(string $table, Closure $columns): void
    {
        if (!Schema::hasTable($table)) {
            Schema::create($table, $columns);
        }
    }

    public function down()
    {
        foreach (['seats', 'challenges', 'keys', 'devices', 'scope'] as $name) {
            Schema::dropIfExists('v2_dt_hw_' . $name);
        }
    }
}
