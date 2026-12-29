<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'rejection_reason')) {
                $table->string('rejection_reason', 500)
                    ->nullable()
                    ->after('status');
            }
        });

        if (Schema::hasTable('orders') && DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE orders MODIFY COLUMN status ENUM('preparing', 'sent', 'received', 'rejected') NOT NULL DEFAULT 'preparing'"
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders') && DB::getDriverName() === 'mysql') {
            DB::statement("UPDATE orders SET status = 'preparing' WHERE status = 'rejected'");
            DB::statement(
                "ALTER TABLE orders MODIFY COLUMN status ENUM('preparing', 'sent', 'received') NOT NULL DEFAULT 'preparing'"
            );
        }

        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'rejection_reason')) {
                $table->dropColumn('rejection_reason');
            }
        });
    }
};
