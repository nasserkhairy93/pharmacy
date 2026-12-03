<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Every closed shift, so the next one starts where the last one ended. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_closes', function (Blueprint $t) {
            $t->id();
            $t->string('opened_at', 19);
            $t->string('closed_at', 19);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->integer('invoices')->default(0);
            $t->integer('revenue_cents')->default(0);
            $t->integer('cost_cents')->default(0);
            $t->integer('profit_cents')->default(0);
            $t->integer('discount_cents')->default(0);
            $t->integer('returns_cents')->default(0);
            $t->index('closed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_closes');
    }
};
