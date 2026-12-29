<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'latitude')) {
                $table->decimal('latitude', 10, 7)->nullable()->after('location_details');
            }
            if (! Schema::hasColumn('users', 'longitude')) {
                $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            }
            if (! Schema::hasColumn('users', 'sham_cash_image_url')) {
                $table->string('sham_cash_image_url', 500)->nullable()->after('avatar_url');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'payment_method')) {
                $table->string('payment_method', 50)
                    ->default('cash_on_delivery')
                    ->after('payment_info');
            }
            if (! Schema::hasColumn('orders', 'transaction_reference')) {
                $table->string('transaction_reference', 255)
                    ->nullable()
                    ->after('payment_method');
            }
        });

        Schema::table('books', function (Blueprint $table) {
            $table->decimal('price', 12, 2)->default(0)->change();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('unit_price', 12, 2)->default(0)->change();
        });

        if (! Schema::hasTable('otp_codes')) {
            Schema::create('otp_codes', function (Blueprint $table) {
                $table->id();
                $table->string('phone', 25)->index();
                $table->string('purpose', 32)->index(); // register | password_reset
                $table->string('code', 10);
                $table->string('reset_token', 128)->nullable()->index();
                $table->timestamp('expires_at');
                $table->timestamp('verified_at')->nullable();
                $table->timestamps();

                $table->index(['phone', 'purpose']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_codes');

        Schema::table('orders', function (Blueprint $table) {
            $drops = [];
            if (Schema::hasColumn('orders', 'transaction_reference')) {
                $drops[] = 'transaction_reference';
            }
            if (Schema::hasColumn('orders', 'payment_method')) {
                $drops[] = 'payment_method';
            }
            if (! empty($drops)) {
                $table->dropColumn($drops);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            $drops = [];
            if (Schema::hasColumn('users', 'sham_cash_image_url')) {
                $drops[] = 'sham_cash_image_url';
            }
            if (Schema::hasColumn('users', 'longitude')) {
                $drops[] = 'longitude';
            }
            if (Schema::hasColumn('users', 'latitude')) {
                $drops[] = 'latitude';
            }
            if (! empty($drops)) {
                $table->dropColumn($drops);
            }
        });
    }
};
