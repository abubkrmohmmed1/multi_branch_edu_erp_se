<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('audit_logs')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('audit_logs', 'actor_name')) {
                $table->string('actor_name', 120)->nullable()->after('user_id');
            }
            if (!Schema::hasColumn('audit_logs', 'actor_role')) {
                $table->string('actor_role', 60)->nullable()->after('actor_name');
            }
            if (!Schema::hasColumn('audit_logs', 'ip_address')) {
                $table->string('ip_address', 45)->nullable()->after('actor_role');
            }
            if (!Schema::hasColumn('audit_logs', 'user_agent')) {
                $table->string('user_agent', 255)->nullable()->after('ip_address');
            }
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index(['branch_id', 'created_at'], 'audit_logs_branch_created_idx');
            $table->index(['user_id', 'created_at'], 'audit_logs_user_created_idx');
            $table->index('action', 'audit_logs_action_idx');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('audit_logs')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('audit_logs_branch_created_idx');
            $table->dropIndex('audit_logs_user_created_idx');
            $table->dropIndex('audit_logs_action_idx');
            foreach (['actor_name', 'actor_role', 'ip_address', 'user_agent'] as $col) {
                if (Schema::hasColumn('audit_logs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
