<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('new');
            $table->integer('amount')->nullable();
            $table->json('meta')->nullable();
            $table->json('tags')->nullable();
            $table->json('settings')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->boolean('is_open')->default(true);
            $table->double('rate')->nullable();
            $table->timestamps();
        });
    }
};
