<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->nullable()->unique();
            $table->integer('qty')->default(0);
            $table->decimal('price', 8, 2)->default(0);
            $table->json('meta')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();
        });
        Schema::create('soft_items', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('labels', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('item_label', function (Blueprint $table) {
            $table->foreignId('item_id');
            $table->foreignId('label_id');
            $table->integer('rank')->default(0);
            $table->unique(['item_id', 'label_id']);
        });
        Schema::create('children', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('items')->cascadeOnDelete();
            $table->string('name');
        });
        Schema::create('counters', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->integer('n')->default(0);
            $table->timestamps();
        });
    }
};
