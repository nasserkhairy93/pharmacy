<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A box of 20 strips leaves the shelf as 20 strips but is paid for as one box. The movement keeps the
 * stock quantity, the unit the cashier typed, and the money that line actually brought in, so a box
 * sale cannot be counted as one strip or one strip's price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $t) {
            $t->integer('amount_cents')->default(0);   // signed money this row put on the invoice
            $t->integer('pack_qty')->default(1);       // stock units in one sold unit (20 strips in a box)
            $t->string('unit', 12)->default('');       // what the cashier typed: علبة / شريط
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $t) {
            $t->dropColumn(['amount_cents', 'pack_qty', 'unit']);
        });
    }
};
