<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Arabic dosing instructions printed on the sticker that goes on the box. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dose_labels', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sale_id');
            $t->unsignedBigInteger('drug_id');
            $t->string('dose', 40)->default('');        // قرص / نص قرص / 5 مل
            $t->integer('times')->default(0);           // how many times a day
            $t->string('timing', 40)->default('');      // بعد الأكل، على الريق...
            $t->integer('days')->default(0);
            $t->string('note', 80)->default('');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('at', 19);
            $t->unique(['sale_id', 'drug_id']);
            $t->index('sale_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dose_labels');
    }
};
