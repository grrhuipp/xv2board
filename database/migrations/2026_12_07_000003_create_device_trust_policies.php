<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeviceTrustPolicies extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_dt_policy')) {
            Schema::create('v2_dt_policy', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
                $table->unsignedInteger('revision')->default(0);
                $table->unsignedInteger('rule_version')->default(1);
                $table->longText('settings_json')->nullable();
                $table->text('encrypted_site_key')->nullable();
            });
        }
        if (!Schema::hasTable('v2_dt_policy_rules')) {
            Schema::create('v2_dt_policy_rules', function (Blueprint $table) {
                $table->unsignedInteger('rule_version')->primary();
                $table->unsignedBigInteger('effective_from');
                $table->unsignedBigInteger('effective_until')->nullable();
                $table->longText('settings_json');
            });
        }
        if (!Schema::hasTable('v2_dt_node_rule_grants')) {
            Schema::create('v2_dt_node_rule_grants', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('node_id');
                $table->unsignedInteger('rule_version');
                $table->unsignedBigInteger('applied_at');
                $table->unsignedBigInteger('lease_until');
                $table->index(['node_id', 'rule_version', 'applied_at', 'lease_until'], 'dt_rule_grant_lookup');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_dt_node_rule_grants');
        Schema::dropIfExists('v2_dt_policy_rules');
        Schema::dropIfExists('v2_dt_policy');
    }
}
