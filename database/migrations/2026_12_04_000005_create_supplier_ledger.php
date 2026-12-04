<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What each supplier is owed: the invoices that added, the payments and returns that took away. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_ledger', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('supplier_id');
            $t->string('at', 19);
            $t->string('kind', 16);                     // invoice | payment | return
            $t->integer('amount_cents')->default(0);    // plus = we owe more, minus = paid or credited
            $t->string('method', 16)->default('');      // cash | transfer | return
            $t->string('ref', 32)->default('');
            $t->unsignedBigInteger('purchase_id')->nullable();
            $t->string('note', 255)->default('');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->foreign('supplier_id')->references('id')->on('suppliers');
            $t->index(['supplier_id', 'at']);
        });

        // every invoice already on the books becomes a ledger line, so balances start correct
        foreach (DB::table('purchases')->where('total_cents', '>', 0)->get() as $p) {
            DB::table('supplier_ledger')->insert([
                'supplier_id' => $p->supplier_id, 'at' => $p->at, 'kind' => 'invoice',
                'amount_cents' => (int) $p->total_cents, 'method' => '', 'ref' => $p->ref,
                'purchase_id' => $p->id, 'note' => '', 'user_id' => $p->created_by,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_ledger');
    }
};
