<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Every price a drug has had, so a change can be seen and explained later. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drug_prices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('drug_id');
            $t->integer('price_cents');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('note', 120)->default('');
            $t->string('at', 19);
            $t->index(['drug_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drug_prices');
    }
};
