<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('counters', function (Blueprint $table) {
            $table->id();
            $table->string('page')->unique();
            $table->integer('views')->default(0);
        });
        Schema::create('loose_counters', function (Blueprint $table) {
            $table->id();
            $table->string('page');
            $table->integer('views')->default(0);
        });
        Schema::create('seats', function (Blueprint $table) {
            $table->id();
            $table->string('holder')->nullable();
        });
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('open');
        });
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('ref')->unique();
        });
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->integer('balance')->default(0);
        });
    }
};
