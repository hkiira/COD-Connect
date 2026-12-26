<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('supplier_order_receipt_allocations')) {
            return;
        }

        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $row = DB::selectOne(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['supplier_order_receipt_allocations']
        );

        $engine = $row ? strtoupper((string) ($row->ENGINE ?? $row->engine ?? '')) : '';
        if ($engine !== '' && $engine !== 'INNODB') {
            DB::statement('ALTER TABLE `supplier_order_receipt_allocations` ENGINE=InnoDB');
        }
    }

    public function down(): void
    {
        // Intentionally left as a no-op: reverting InnoDB back to MyISAM breaks transaction rollback guarantees.
    }
};
