<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('members', function (Blueprint $t) { $t->id(); $t->string('email', 20)->unique(); });
        Schema::create('seats', function (Blueprint $t) { $t->id(); $t->string('code')->unique(); $t->unsignedBigInteger('member_id')->nullable()->unique(); });
        Schema::create('wallets', function (Blueprint $t) { $t->id(); $t->unsignedInteger('cents')->default(0); });
        Schema::create('coupons', function (Blueprint $t) { $t->id(); $t->string('code'); $t->integer('uses')->default(0); });
        Schema::create('invoices', function (Blueprint $t) { $t->id(); $t->integer('number')->unique(); });
        Schema::create('lines', function (Blueprint $t) { $t->id(); $t->foreignId('invoice_id')->constrained()->cascadeOnDelete(); $t->integer('cents'); });
    }
};
