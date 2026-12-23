<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('accounts', function (Blueprint $t) { $t->id(); $t->string('owner'); $t->integer('balance')->default(0); $t->unsignedInteger('version')->default(0); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('email')->unique(); $t->timestamps(); });
        Schema::create('leads', function (Blueprint $t) { $t->id(); $t->string('email'); $t->timestamps(); });
        Schema::create('posts', function (Blueprint $t) { $t->id(); $t->integer('likes')->default(0); $t->timestamps(); });
        Schema::create('doctors', function (Blueprint $t) { $t->id(); $t->boolean('on_call')->default(true); $t->timestamps(); });
    }
};
