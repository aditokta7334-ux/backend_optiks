<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            if (! Schema::hasColumn('users', 'is_approved')) {
                Schema::table('users', function (Blueprint $table) {
                    $table->boolean('is_approved')->default(true)->after('role');
                });
            }
            if (! Schema::hasColumn('users', 'approved_at')) {
                Schema::table('users', function (Blueprint $table) {
                    $table->timestamp('approved_at')->nullable()->after('is_approved');
                });
            }
            if (! Schema::hasColumn('users', 'approved_by')) {
                Schema::table('users', function (Blueprint $table) {
                    $table->unsignedBigInteger('approved_by')->nullable()->after('approved_at');
                });
            }
        }

        if (Schema::hasTable('orders')) {
            if (! Schema::hasColumn('orders', 'customer_rating')) {
                Schema::table('orders', function (Blueprint $table) {
                    $table->unsignedTinyInteger('customer_rating')->nullable()->after('customer_points');
                });
            }
            if (! Schema::hasColumn('orders', 'rating_notes')) {
                Schema::table('orders', function (Blueprint $table) {
                    $table->string('rating_notes', 255)->nullable()->after('customer_rating');
                });
            }
            if (! Schema::hasColumn('orders', 'checked_by')) {
                Schema::table('orders', function (Blueprint $table) {
                    $table->string('checked_by', 120)->nullable()->after('rating_notes');
                });
            }
        }

        foreach (['products' => 'unit_id', 'goods_receipts' => 'supplier_id', 'stock_opnames' => 'conducted_by'] as $tableName => $afterCol) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'company_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($afterCol) {
                    $table->foreignId('company_id')
                        ->nullable()
                        ->after($afterCol)
                        ->constrained('companies')
                        ->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['products', 'goods_receipts', 'stock_opnames'] as $tableName) {
            if (Schema::hasColumn($tableName, 'company_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropConstrainedForeignId('company_id');
                });
            }
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                foreach (['customer_rating', 'rating_notes', 'checked_by'] as $col) {
                    if (Schema::hasColumn('orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                foreach (['is_approved', 'approved_at', 'approved_by'] as $col) {
                    if (Schema::hasColumn('users', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
