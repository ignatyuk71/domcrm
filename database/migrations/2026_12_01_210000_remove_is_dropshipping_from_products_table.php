<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL може застосувати видалення індексу навіть у разі помилки видалення колонки.
        if (Schema::hasIndex('products', 'products_is_dropshipping_id_index')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex('products_is_dropshipping_id_index');
            });
        }

        if (Schema::hasColumn('products', 'is_dropshipping')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('is_dropshipping');
            });
        }
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_dropshipping')->default(false);
            $table->index(['is_dropshipping', 'id']);
        });
    }
};
