<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            if (! Schema::hasColumn('categories', 'parent_id')) {
                $table->foreignId('parent_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('categories')
                    ->nullOnDelete();
            }
        });

        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'points')) {
                $table->integer('points')->default(0)->after('medical_notes');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'medical_notes')) {
                $table->text('medical_notes')->nullable()->after('customer_address');
            }
            if (! Schema::hasColumn('orders', 'customer_points')) {
                $table->integer('customer_points')->default(0)->after('medical_notes');
            }
        });

        Schema::table('order_prescriptions', function (Blueprint $table) {
            if (! Schema::hasColumn('order_prescriptions', 'visus_mode')) {
                $table->string('visus_mode', 20)->default('administrator')->after('order_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('order_prescriptions', function (Blueprint $table) {
            if (Schema::hasColumn('order_prescriptions', 'visus_mode')) {
                $table->dropColumn('visus_mode');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['medical_notes', 'customer_points'],
                fn (string $col) => Schema::hasColumn('orders', $col)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasColumn('customers', 'points')) {
                $table->dropColumn('points');
            }
        });

        Schema::table('categories', function (Blueprint $table) {
            if (Schema::hasColumn('categories', 'parent_id')) {
                $table->dropConstrainedForeignId('parent_id');
            }
        });
    }
};
