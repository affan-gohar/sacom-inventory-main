<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a branch-local product's selling_price is a real unit/staff price. Local products
     * created before this had selling_price copied from their purchase cost, so they start false and
     * show no price to other branches until one is entered. Main catalogue products ignore it.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('has_staff_price')->default(false)->after('purchase_cost');
        });
    }

    /** Reverse: drop the column. Staff prices already entered stay in selling_price. */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('has_staff_price');
        });
    }
};
