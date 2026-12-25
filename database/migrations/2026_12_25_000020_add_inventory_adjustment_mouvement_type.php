<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('mouvement_types')->where('id', 7)->exists()) {
            DB::table('mouvement_types')->insert([
                'id' => 7,
                'title' => "Ajustement d'inventaire",
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('mouvements')
            ->where('mouvement_type_id', 1)
            ->where('description', 'like', "Ajustement d'inventaire:%")
            ->update(['mouvement_type_id' => 7]);
    }

    public function down(): void
    {
        DB::table('mouvements')
            ->where('mouvement_type_id', 7)
            ->where('description', 'like', "Ajustement d'inventaire:%")
            ->update(['mouvement_type_id' => 1]);

        if (! DB::table('mouvements')->where('mouvement_type_id', 7)->exists()) {
            DB::table('mouvement_types')->where('id', 7)->delete();
        }
    }
};
