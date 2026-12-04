<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Writing off expired or damaged stock: a numbered document with the items, the value, and who signed it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('destructions', function (Blueprint $t) {
            $t->id();
            $t->string('ref', 32)->unique();
            $t->string('at', 19);
            $t->unsignedBigInteger('user_id');
            $t->string('reason', 20)->default('expired');
            $t->string('note', 255)->default('');
            $t->string('witness', 120)->default('');
            $t->unsignedInteger('items')->default(0);
            $t->unsignedInteger('qty')->default(0);
            $t->unsignedBigInteger('value_cents')->default(0);
            $t->index('at');
        });

        Schema::create('destruction_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('destruction_id');
            $t->unsignedBigInteger('batch_id');
            $t->unsignedBigInteger('drug_id');
            $t->string('batch_no', 64)->default('');
            $t->string('expiry', 10)->default('');
            $t->integer('qty');
            $t->unsignedBigInteger('cost_cents')->default(0);
            $t->index('destruction_id');
            $t->index('drug_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('destruction_lines');
        Schema::dropIfExists('destructions');
    }
};
