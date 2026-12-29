<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('otp_codes')) {
            return;
        }

        // Purge legacy plaintext OTP records before switching to hashed digests.
        DB::table('otp_codes')->delete();

        Schema::table('otp_codes', function (Blueprint $table) {
            $table->string('code', 128)->change();

            if (! Schema::hasColumn('otp_codes', 'attempts')) {
                $table->unsignedTinyInteger('attempts')->default(0)->after('code');
            }
            if (! Schema::hasColumn('otp_codes', 'max_attempts')) {
                $table->unsignedTinyInteger('max_attempts')->default(5)->after('attempts');
            }
            if (! Schema::hasColumn('otp_codes', 'locked_until')) {
                $table->timestamp('locked_until')->nullable()->after('max_attempts');
            }
            if (! Schema::hasColumn('otp_codes', 'last_sent_at')) {
                $table->timestamp('last_sent_at')->nullable()->after('locked_until');
            }
            if (! Schema::hasColumn('otp_codes', 'ip_address')) {
                $table->string('ip_address', 45)->nullable()->after('last_sent_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('otp_codes')) {
            return;
        }

        DB::table('otp_codes')->delete();

        Schema::table('otp_codes', function (Blueprint $table) {
            $drops = [];
            foreach (['ip_address', 'last_sent_at', 'locked_until', 'max_attempts', 'attempts'] as $col) {
                if (Schema::hasColumn('otp_codes', $col)) {
                    $drops[] = $col;
                }
            }
            if (! empty($drops)) {
                $table->dropColumn($drops);
            }
            $table->string('code', 10)->change();
        });
    }
};
