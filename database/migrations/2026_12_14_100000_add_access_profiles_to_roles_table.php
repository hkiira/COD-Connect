<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->string('access_profile', 80)->nullable()->after('role_type_id');
            $table->boolean('auto_sync_permissions')->default(false)->after('access_profile');
            $table->index('access_profile');
            $table->index('auto_sync_permissions');
        });

        $aliases = [
            'super-admin' => 'super_admin',
            'administrateur' => 'admin',
            'admin' => 'admin',
            'adminss' => 'admin',
            'manager' => 'manager',
            'agent de saisi' => 'data_entry',
            'agent de saisie' => 'data_entry',
            'agent de confirmation' => 'confirmation_agent',
            'confirmateur' => 'confirmation_agent',
            'agent de préparation' => 'preparation_agent',
            'agent de preparation' => 'preparation_agent',
            'agent de pr??paration' => 'preparation_agent',
            'agent de suivi' => 'tracking_agent',
            'agent de recouverement' => 'recovery_agent',
            'agent de recouvrement' => 'recovery_agent',
            'comptable' => 'accountant',
            'caissier' => 'cashier',
        ];

        foreach ($aliases as $roleName => $profile) {
            DB::table('roles')->whereRaw('LOWER(name) = ?', [$roleName])->update([
                'access_profile' => $profile,
                'auto_sync_permissions' => true,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropIndex(['access_profile']);
            $table->dropIndex(['auto_sync_permissions']);
            $table->dropColumn(['access_profile', 'auto_sync_permissions']);
        });
    }
};
