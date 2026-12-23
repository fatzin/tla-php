<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('email')->unique(); $table->string('password'); $table->rememberToken();
            $table->unsignedInteger('points')->default(0); $table->boolean('is_admin')->default(false); $table->boolean('is_blocked')->default(false); $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id(); $table->string('name', 50); $table->string('slug', 30)->unique(); $table->decimal('price', 8, 2); $table->integer('stock')->default(0)->comment('How many are left; not less than 0'); $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id(); $table->foreignId('user_id')->constrained()->cascadeOnDelete(); $table->enum('status', ['new', 'paid', 'sent'])->default('new'); $table->decimal('total', 10, 2)->default(0);
            $table->unsignedTinyInteger('receipts')->default(0); $table->timestamp('paid_at')->nullable(); $table->timestamps(); $table->softDeletes(); $table->index(['user_id', 'status']);
        });
        Schema::create('lines', function (Blueprint $table) {
            $table->id(); $table->foreignId('order_id')->constrained()->cascadeOnDelete(); $table->foreignId('product_id')->constrained(); $table->unsignedInteger('count'); $table->decimal('price', 8, 2); $table->unique(['order_id', 'product_id']);
        });
        Schema::create('notifications', function (Blueprint $table) { $table->uuid('id')->primary(); $table->string('type'); $table->morphs('notifiable'); $table->text('data'); $table->timestamp('read_at')->nullable(); $table->timestamps(); });
        Schema::create('jobs', function (Blueprint $table) { $table->id(); $table->string('queue')->index(); $table->longText('payload'); $table->unsignedSmallInteger('attempts'); $table->unsignedInteger('reserved_at')->nullable(); $table->unsignedInteger('available_at'); $table->unsignedInteger('created_at'); });
        Schema::create('failed_jobs', function (Blueprint $table) { $table->id(); $table->string('uuid')->unique(); $table->text('connection'); $table->text('queue'); $table->longText('payload'); $table->longText('exception'); $table->timestamp('failed_at')->useCurrent(); });
    }
};
