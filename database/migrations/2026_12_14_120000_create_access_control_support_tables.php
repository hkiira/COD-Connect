<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('account_user', 'access_version')) {
            Schema::table('account_user', function (Blueprint $table) {
                $table->unsignedBigInteger('access_version')->default(1)->after('statut');
            });
        }

        if (! Schema::hasTable('access_permission_overrides')) {
            Schema::create('access_permission_overrides', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('account_id')->index();
                $table->unsignedBigInteger('account_user_id')->index();
                $table->unsignedBigInteger('permission_id')->index();
                $table->string('effect', 8);
                $table->string('reason', 500)->nullable();
                $table->unsignedBigInteger('created_by')->nullable()->index();
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->timestamps();
                $table->unique(['account_user_id', 'permission_id']);
            });
        }

        if (! Schema::hasTable('access_user_scopes')) {
            Schema::create('access_user_scopes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('account_id')->index();
                $table->unsignedBigInteger('account_user_id')->index();
                $table->string('module', 80);
                $table->string('scope_type', 40);
                $table->json('scope_value')->nullable();
                $table->unsignedBigInteger('created_by')->nullable()->index();
                $table->timestamps();
                $table->unique(['account_user_id', 'module']);
            });
        }

        if (! Schema::hasTable('access_audit_logs')) {
            Schema::create('access_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('account_id')->index();
                $table->unsignedBigInteger('actor_account_user_id')->nullable()->index();
                $table->string('action', 120)->index();
                $table->string('subject_type', 120)->nullable();
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->json('before')->nullable();
                $table->json('after')->nullable();
                $table->string('reason', 500)->nullable();
                $table->ipAddress('ip_address')->nullable();
                $table->text('user_agent')->nullable();
                $table->timestamps();
                $table->index(['subject_type', 'subject_id']);
            });
        }

        if (! Schema::hasTable('user_activation_tokens')) {
            Schema::create('user_activation_tokens', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('account_id')->index();
                $table->unsignedBigInteger('account_user_id')->index();
                $table->string('token_hash', 64)->unique();
                $table->unsignedBigInteger('created_by')->nullable()->index();
                $table->timestamp('expires_at')->index();
                $table->timestamp('used_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_activation_tokens');
        Schema::dropIfExists('access_audit_logs');
        Schema::dropIfExists('access_user_scopes');
        Schema::dropIfExists('access_permission_overrides');

        if (Schema::hasColumn('account_user', 'access_version')) {
            Schema::table('account_user', function (Blueprint $table) {
                $table->dropColumn('access_version');
            });
        }
    }
};
