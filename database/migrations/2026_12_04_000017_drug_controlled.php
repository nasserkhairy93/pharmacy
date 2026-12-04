<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A controlled drug (a narcotic or a scheduled item) is marked on the drug itself: it is sold by the
 * pharmacist only, and every sale of it is written into the audit log with the invoice number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drugs', function (Blueprint $t) {
            $t->integer('controlled')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('drugs', function (Blueprint $t) {
            $t->dropColumn('controlled');
        });
    }
};
