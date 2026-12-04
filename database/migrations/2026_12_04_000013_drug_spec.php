<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What makes two products the same medicine and not just the same ingredient: strength, form, route
 * and release type, recorded by a person. Until someone confirms them, they cannot qualify a match.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drugs', function (Blueprint $t) {
            $t->string('route', 16)->nullable();           // oral | topical | inhaled | ...
            $t->string('release_type', 16)->nullable();    // immediate | extended | ...
            $t->string('spec_verified_at', 19)->nullable();
            $t->unsignedBigInteger('spec_verified_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('drugs', function (Blueprint $t) {
            $t->dropColumn(['route', 'release_type', 'spec_verified_at', 'spec_verified_by']);
        });
    }
};
