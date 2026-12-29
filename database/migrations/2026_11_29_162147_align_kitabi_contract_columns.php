<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'payment_info')) {
                $table->string('payment_info')->nullable()->after('location_details');
            }
            if (! Schema::hasColumn('users', 'avatar_url')) {
                $table->string('avatar_url')->nullable()->after('payment_info');
            }
        });

        Schema::table('categories', function (Blueprint $table) {
            if (! Schema::hasColumn('categories', 'icon_key')) {
                $table->string('icon_key')->nullable()->after('name_en');
            }
        });

        Schema::table('books', function (Blueprint $table) {
            if (! Schema::hasColumn('books', 'cover_url')) {
                $table->string('cover_url')->nullable()->after('description');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'order_number')) {
                $table->string('order_number')->nullable()->unique()->after('id');
            }
            if (! Schema::hasColumn('orders', 'stock_deducted')) {
                $table->boolean('stock_deducted')->default(false)->after('payment_status');
            }
        });

        if (Schema::hasTable('orders')) {
            DB::statement("UPDATE orders SET status = 'sent' WHERE status = 'shipped'");
            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE orders MODIFY COLUMN status ENUM('preparing', 'sent', 'received') NOT NULL DEFAULT 'preparing'");
                DB::statement("ALTER TABLE orders MODIFY COLUMN payment_status ENUM('unpaid', 'paid') NOT NULL DEFAULT 'unpaid'");
            } else {
                Schema::table('orders', function (Blueprint $table) {
                    $table->string('status', 32)->default('preparing')->change();
                    $table->string('payment_status', 32)->default('unpaid')->change();
                });
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'avatar_url')) {
                $table->dropColumn('avatar_url');
            }
            if (Schema::hasColumn('users', 'payment_info')) {
                $table->dropColumn('payment_info');
            }
        });

        Schema::table('categories', function (Blueprint $table) {
            if (Schema::hasColumn('categories', 'icon_key')) {
                $table->dropColumn('icon_key');
            }
        });

        Schema::table('books', function (Blueprint $table) {
            if (Schema::hasColumn('books', 'cover_url')) {
                $table->dropColumn('cover_url');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'stock_deducted')) {
                $table->dropColumn('stock_deducted');
            }
            if (Schema::hasColumn('orders', 'order_number')) {
                $table->dropUnique(['order_number']);
                $table->dropColumn('order_number');
            }
        });
    }
};