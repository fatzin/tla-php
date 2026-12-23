<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSubscriptionsTable extends Migration
{
    public function up()
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('plan');
            $table->decimal('price', 8, 2);
            $table->timestamps();
        });
        if (!Schema::hasColumn('subscriptions', 'notes')) {
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->text('notes')->nullable();
            });
        }
    }
}
