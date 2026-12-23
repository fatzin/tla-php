<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('orders', function (Blueprint $t) { $t->id(); $t->integer('total')->default(0); });
        Schema::create('items', function (Blueprint $t) { $t->id(); $t->foreignId('order_id')->constrained(); $t->integer('price'); });
        Schema::create('bookings', function (Blueprint $t) { $t->id(); $t->integer('room')->index(); });
        Schema::create('pages', function (Blueprint $t) { $t->id(); $t->string('url')->unique(); $t->integer('visits')->default(0); });
        Schema::create('stocks', function (Blueprint $t) { $t->id(); $t->integer('quantity'); $t->string('status')->default('new'); });
    }
};
