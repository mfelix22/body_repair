<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('purchase_order_invoices', function (Blueprint $table) {
            $table->boolean('is_prepayment')->default(false)->after('status');
            $table->enum('invoice_type', ['dp', 'pelunasan', 'full'])->default('full')->after('is_prepayment');
            $table->enum('pembayaran', ['tunai', 'non_tunai'])->nullable()->after('invoice_type');
            $table->string('bank_account')->nullable()->after('pembayaran');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_order_invoices', function (Blueprint $table) {
            $table->dropColumn(['is_prepayment', 'invoice_type', 'pembayaran', 'bank_account']);
        });
    }
};
