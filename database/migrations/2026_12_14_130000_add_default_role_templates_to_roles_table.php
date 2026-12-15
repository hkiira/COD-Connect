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
            $table->string('template_key', 80)->nullable()->after('access_profile');
            $table->unsignedBigInteger('source_role_id')->nullable()->after('template_key');
            $table->index('template_key');
            $table->index('source_role_id');
        });

        $profiles = [
            'super_admin' => ['super-admin', 'super admin'],
            'admin' => ['administrateur', 'admin', 'adminss'],
            'manager' => ['manager'],
            'data_entry' => ['agent de saisi', 'agent de saisie'],
            'confirmation_agent' => ['agent de confirmation', 'confirmateur'],
            'preparation_agent' => ['agent de préparation', 'agent de preparation', 'agent de pr??paration'],
            'tracking_agent' => ['agent de suivi'],
            'recovery_agent' => ['agent de recouverement', 'agent de recouvrement'],
            'accountant' => ['comptable'],
            'cashier' => ['caissier'],
        ];

        foreach ($profiles as $profile => $names) {
            $role = DB::table('roles')
                ->where('guard_name', 'api')
                ->where(function ($query) use ($profile, $names) {
                    $query->where('template_key', $profile)
                        ->orWhere(function ($profileQuery) use ($profile) {
                            $profileQuery->where('access_profile', $profile)
                                ->where('auto_sync_permissions', 1);
                        })
                        ->orWhereIn(DB::raw('LOWER(name)'), array_map('strtolower', $names));
                })
                ->orderByRaw('CASE WHEN template_key = ? THEN 0 WHEN access_profile = ? THEN 1 ELSE 2 END', [$profile, $profile])
                ->orderBy('id')
                ->first();

            if (!$role) {
                $now = now();
                $roleId = DB::table('roles')->insertGetId([
                    'name' => $names[0],
                    'guard_name' => 'api',
                    'statut' => 1,
                    'access_profile' => $profile,
                    'auto_sync_permissions' => true,
                    'template_key' => $profile,
                    'source_role_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $role = (object) ['id' => $roleId];
            }

            DB::table('roles')->where('id', $role->id)->update([
                'access_profile' => $profile,
                'auto_sync_permissions' => true,
                'template_key' => $profile,
                'source_role_id' => null,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropIndex(['template_key']);
            $table->dropIndex(['source_role_id']);
            $table->dropColumn(['template_key', 'source_role_id']);
        });
    }
};
