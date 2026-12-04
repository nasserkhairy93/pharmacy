<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the cashier counted in the drawer when the shift was closed, and the gap to what the shift says. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_closes', function (Blueprint $t) {
            $t->integer('counted_cash_cents')->nullable();
            $t->integer('cash_diff_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shift_closes', function (Blueprint $t) {
            $t->dropColumn(['counted_cash_cents', 'cash_diff_cents']);
        });
    }
};
