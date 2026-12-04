<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where the money actually came from: the drawer or the card machine. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->unsignedBigInteger('paid_cash_cents')->default(0);
            $t->unsignedBigInteger('paid_card_cents')->default(0);
        });

        Schema::table('shift_closes', function (Blueprint $t) {
            $t->unsignedBigInteger('card_expected_cents')->default(0);
            $t->unsignedBigInteger('card_counted_cents')->nullable();
            $t->integer('card_diff_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->dropColumn('paid_cash_cents');
            $t->dropColumn('paid_card_cents');
        });
        Schema::table('shift_closes', function (Blueprint $t) {
            $t->dropColumn('card_expected_cents');
            $t->dropColumn('card_counted_cents');
            $t->dropColumn('card_diff_cents');
        });
    }
};
