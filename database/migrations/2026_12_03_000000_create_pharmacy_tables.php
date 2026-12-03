<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pharmacy tables. Money is stored in piasters (integers) everywhere, never floats: a price of
 * 12.50 is 1250. Quantities are whole units (strips when a drug has strips_per_box).
 *
 * Timestamps are local wall-clock strings (Africa/Cairo) like the rest of this app, so a day
 * report is a simple date prefix and never drifts with a timezone conversion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ph_users', function (Blueprint $t) {
            $t->id();
            $t->string('username', 64)->unique();
            $t->string('full_name', 128)->default('');
            $t->string('password_hash');
            $t->string('role', 16);                 // admin | pharmacist | cashier
            $t->integer('active')->default(1);
            $t->string('at', 19);
        });

        Schema::create('ph_settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->string('value')->default('');
        });

        Schema::create('ph_counters', function (Blueprint $t) {
            $t->string('name', 16)->primary();
            $t->integer('value')->default(0);
        });

        Schema::create('suppliers', function (Blueprint $t) {
            $t->id();
            $t->string('name', 160)->unique();
            $t->string('phone', 32)->default('');
        });

        Schema::create('drugs', function (Blueprint $t) {
            $t->id();
            $t->string('name_en', 255);
            $t->string('name_ar', 255)->default('');
            $t->text('active_ingredient')->default('');
            $t->string('manufacturer', 255)->default('');
            $t->string('barcode', 64)->nullable()->unique();
            $t->integer('price_cents')->default(0);      // selling price per box
            $t->integer('min_stock')->default(5);
            $t->integer('strips_per_box')->nullable();
            $t->integer('active')->default(1);
            $t->text('search_key')->default('');          // normalised Arabic + English, filled by the app
            $t->text('skeleton')->default('');             // letters only, no long vowels, so بنادول finds بانادول
            $t->unique(['name_en', 'manufacturer']);
            $t->index('name_en');
            $t->index('name_ar');
            $t->index('search_key');
            $t->index('skeleton');
        });

        Schema::create('batches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('drug_id');
            $t->string('batch_no', 64)->default('-');
            $t->string('expiry', 10);                     // YYYY-MM-DD, last day of the printed month
            $t->integer('qty_on_hand')->default(0);
            $t->integer('cost_cents');
            $t->index(['drug_id', 'expiry']);
            $t->foreign('drug_id')->references('id')->on('drugs');
        });

        Schema::create('purchases', function (Blueprint $t) {
            $t->id();
            $t->string('ref', 32)->unique();
            $t->unsignedBigInteger('supplier_id');
            $t->string('supplier_invoice_no', 64)->default('');
            $t->string('invoice_date', 10);
            $t->integer('total_cents')->default(0);
            $t->unsignedBigInteger('created_by');
            $t->string('at', 19);
        });

        Schema::create('sales', function (Blueprint $t) {
            $t->id();
            $t->string('ref', 32)->unique();
            $t->string('customer', 128)->default('');
            $t->integer('discount_bp')->default(0);        // percent × 100 (12.5% = 1250)
            $t->integer('gross_cents')->default(0);
            $t->integer('net_cents')->default(0);
            $t->unsignedBigInteger('created_by');
            $t->string('at', 19);
            $t->index('at');
        });

        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->string('at', 19);
            $t->string('type', 24);                       // purchase | sale | customer_return | supplier_return | adjustment
            $t->unsignedBigInteger('drug_id');
            $t->unsignedBigInteger('batch_id');
            $t->integer('qty');                            // signed: + into stock, − out of stock
            $t->integer('unit_price_cents')->default(0);   // net selling price per unit
            $t->integer('unit_cost_cents')->default(0);
            $t->string('ref', 48)->default('');
            $t->string('party', 160)->default('');
            $t->string('note', 255)->default('');
            $t->unsignedBigInteger('purchase_id')->nullable();
            $t->unsignedBigInteger('sale_id')->nullable();
            $t->unsignedBigInteger('returns_movement_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->index('at');
            $t->index('type');
            $t->index('drug_id');
            $t->index('sale_id');
            $t->index('returns_movement_id');
        });

        Schema::create('audit_log', function (Blueprint $t) {
            $t->id();
            $t->string('at', 19);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action', 64);
            $t->string('detail', 255)->default('');
            $t->index('at');
        });

        foreach (['near_expiry_days' => '90', 'max_discount_pct' => '10'] as $k => $v) {
            DB::table('ph_settings')->insertOrIgnore(['key' => $k, 'value' => $v]);
        }
    }

    public function down(): void
    {
        foreach (['audit_log', 'stock_movements', 'sales', 'purchases', 'batches', 'drugs', 'suppliers', 'ph_counters', 'ph_settings', 'ph_users'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
