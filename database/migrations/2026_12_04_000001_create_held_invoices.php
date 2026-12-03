<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An invoice the cashier parked to serve the next customer first. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('held_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60)->default('');
            $t->string('customer', 120)->default('');
            $t->text('lines');                       // the cart as the screen had it
            $t->integer('total_cents')->default(0);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('at', 19);
            $t->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_invoices');
    }
};
