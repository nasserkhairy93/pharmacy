<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One invoice per checkout attempt. The sell screen sends a key with the invoice it is saving; a
 * second click, a double tap or a retry after a slow screen carries the same key, so the server
 * answers with the invoice it already saved instead of making a second one and taking the stock twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->string('request_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->dropColumn('request_key');
        });
    }
};
