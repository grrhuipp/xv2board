<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeviceTrustPilot extends Migration
{
    public function up()
    {
        // Only new tables. Each independent DDL step is resumable on MySQL.
        $this->create('v2_dt_challenges', function (Blueprint $t) {
            $t->char('id', 64)->primary();
            $t->unsignedBigInteger('user_id')->index();
            $t->char('install_id', 64);
            $t->unsignedBigInteger('expires_at')->index();
        });
        $this->create('v2_dt_credentials', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->char('install_id', 64);
            $t->string('binding_device_id', 128);
            $t->unsignedInteger('generation')->default(1);
            $t->text('protocol_secret');
            $t->unsignedBigInteger('revoked_at')->nullable();
            $t->unsignedBigInteger('created_at');
            $t->unsignedBigInteger('updated_at');
            $t->unique(['user_id', 'install_id']);
        });
        $this->create('v2_dt_node_state', function (Blueprint $t) {
            $t->unsignedBigInteger('node_id')->primary();
            $t->char('offered_revision', 64)->nullable();
            $t->char('offered_digest', 64)->nullable();
            $t->unsignedBigInteger('offered_at')->nullable();
            $t->char('applied_revision', 64)->nullable();
            $t->unsignedBigInteger('lease_until')->default(0);
        });
        $this->create('v2_dt_node_grants', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('node_id');
            $t->unsignedBigInteger('credential_id');
            $t->unsignedInteger('generation');
            $t->unsignedBigInteger('applied_at');
            $t->unsignedBigInteger('lease_until');
            $t->index(['node_id','credential_id','generation','applied_at','lease_until'], 'dt_grant_lookup');
        });
        $this->create('v2_dt_usage_batches', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('node_id');
            $t->char('batch_id', 36);
            $t->char('payload_sha256', 64);
            $t->unsignedInteger('record_count');
            $t->unsignedBigInteger('received_at');
            $t->unique(['node_id','batch_id']);
        });
        $this->create('v2_dt_usage_records', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('batch_pk')->index();
            $t->unsignedBigInteger('node_id');
            $t->char('sample_id', 36);
            $t->char('sample_sha256', 64);
            $t->unsignedBigInteger('credential_id');
            $t->unsignedInteger('generation');
            $t->unsignedBigInteger('account_id');
            $t->char('install_id', 64);
            $t->string('protocol', 16);
            $t->unsignedBigInteger('started_at');
            $t->unsignedBigInteger('ended_at');
            $t->unsignedBigInteger('bytes_up');
            $t->unsignedBigInteger('bytes_down');
            $t->unsignedInteger('rule_version');
            $t->longText('observations');
            $t->unique(['node_id','sample_id']);
            $t->index(['node_id','started_at']);
            $t->index(['install_id','started_at']);
            $t->index(['account_id','started_at']);
        });
    }

    private function create(string $name, Closure $columns): void
    {
        if (!Schema::hasTable($name)) {
            Schema::create($name, $columns);
        }
    }

    public function down()
    {
        foreach (['usage_records', 'usage_batches', 'node_grants', 'node_state', 'credentials', 'challenges'] as $table) {
            Schema::dropIfExists('v2_dt_' . $table);
        }
    }
}
