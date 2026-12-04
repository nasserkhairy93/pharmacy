<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A photo of the prescription that came with an invoice, stored on this machine. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prescriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sale_id');
            $t->string('path', 255);
            $t->string('mime', 64);
            $t->integer('bytes')->default(0);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('at', 19);
            $t->index('sale_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescriptions');
    }
};
