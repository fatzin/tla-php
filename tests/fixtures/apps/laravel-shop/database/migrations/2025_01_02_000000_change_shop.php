<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('products', 'sku')) { Schema::table('products', fn (Blueprint $table) => $table->string('sku', 10)->nullable()->after('slug')); }
        Schema::table('products', function (Blueprint $table) { $table->unique('sku'); });
        Schema::table('products', function (Blueprint $table) { $table->dropUnique(['sku']); });
        Schema::table('products', function (Blueprint $table) { $table->dropColumn('sku'); $table->string('name', 60)->change(); });
        DB::statement('ALTER TABLE products ADD CONSTRAINT price_ok CHECK (price >= 0)');
    }
};
