<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Customer files, their money ledger (credit and payments), and points on the sale. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('name', 128);
            $t->string('phone', 32)->default('');
            $t->string('note', 255)->default('');
            $t->integer('credit_limit_cents')->default(0);
            $t->integer('active')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('at', 19);
            $t->index('name');
            $t->index('phone');
        });

        Schema::create('customer_ledger', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id');
            $t->string('at', 19);
            $t->string('kind', 16);                     // charge | payment | points_earn | points_redeem
            $t->integer('amount_cents')->default(0);    // plus = he owes more, minus = he paid
            $t->integer('points')->default(0);          // plus = earned, minus = redeemed
            $t->string('ref', 32)->default('');
            $t->unsignedBigInteger('sale_id')->nullable();
            $t->string('note', 255)->default('');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->foreign('customer_id')->references('id')->on('customers');
            $t->index(['customer_id', 'at']);
        });

        Schema::table('sales', function (Blueprint $t) {
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->integer('points_cents')->default(0);    // value of the points redeemed on this invoice
            $t->integer('credit_cents')->default(0);    // what was left owing on this invoice
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->dropColumn(['customer_id', 'points_cents', 'credit_cents']);
        });
        Schema::dropIfExists('customer_ledger');
        Schema::dropIfExists('customers');
    }
};
