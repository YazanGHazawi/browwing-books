<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'phone')) {
                $table->string('phone')->unique()->nullable()->after('name');
            }
            if (! Schema::hasColumn('users', 'role')) {
                $table->string('role')->default('borrower')->after('password');
            }
            if (! Schema::hasColumn('users', 'locale')) {
                $table->string('locale', 5)->default('ar')->after('role');
            }
            if (! Schema::hasColumn('users', 'location_details')) {
                $table->text('location_details')->nullable()->after('locale');
            }
            if (! Schema::hasColumn('users', 'fcm_token')) {
                $table->string('fcm_token')->nullable()->after('location_details');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone', 'role', 'locale', 'location_details', 'fcm_token']);
        });
    }
};
