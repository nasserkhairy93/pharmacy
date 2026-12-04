<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the pharmacist must not have to type again on every visit: the patient's known allergy, and
 * whether she is pregnant. Both live on the customer file and come up automatically on the invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->string('allergies', 120)->default('');
            $t->integer('pregnant')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->dropColumn(['allergies', 'pregnant']);
        });
    }
};
