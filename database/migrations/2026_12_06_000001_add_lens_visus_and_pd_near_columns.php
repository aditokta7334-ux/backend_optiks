<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'lens_sph')) {
                $table->string('lens_sph', 20)->nullable()->after('item_type');
            }
            if (! Schema::hasColumn('products', 'lens_cyl')) {
                $table->string('lens_cyl', 20)->nullable()->after('lens_sph');
            }
            if (! Schema::hasColumn('products', 'lens_add')) {
                $table->string('lens_add', 20)->nullable()->after('lens_cyl');
            }
        });

        Schema::table('order_prescriptions', function (Blueprint $table) {
            if (! Schema::hasColumn('order_prescriptions', 'right_pd_near')) {
                $table->string('right_pd_near', 20)->nullable()->after('right_pd');
            }
            if (! Schema::hasColumn('order_prescriptions', 'left_pd_near')) {
                $table->string('left_pd_near', 20)->nullable()->after('left_pd');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['lens_sph', 'lens_cyl', 'lens_add'],
                fn (string $col) => Schema::hasColumn('products', $col)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('order_prescriptions', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['right_pd_near', 'left_pd_near'],
                fn (string $col) => Schema::hasColumn('order_prescriptions', $col)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
