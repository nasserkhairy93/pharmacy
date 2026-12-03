<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dosage form, pack size and strength, read from the item name. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drugs', function (Blueprint $t) {
            $t->string('dosage_form', 16)->nullable();
            $t->integer('pack_size')->nullable();
            $t->string('pack_unit', 8)->nullable();
            $t->string('strength', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('drugs', function (Blueprint $t) {
            $t->dropColumn(['dosage_form', 'pack_size', 'pack_unit', 'strength']);
        });
    }
};
