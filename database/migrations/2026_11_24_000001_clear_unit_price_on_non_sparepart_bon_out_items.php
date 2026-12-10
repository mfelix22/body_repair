<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Only Section E (sparepart) Bon Out items are billed. The Bon Out forms used to
     * auto-fill "Selling Price" with the item's avg cost for every section, leaving
     * bogus unit_price values on A-D items that showed up as "Billed". Clear them for
     * items that were never pushed into WO billing.
     */
    public function up(): void
    {
        DB::table('bon_out_items')
            ->where(function ($q) {
                $q->where('bon_out_section', '!=', 'E')->orWhereNull('bon_out_section');
            })
            ->whereNotNull('unit_price')
            ->whereNull('work_order_item_id')
            ->whereNotIn('id', DB::table('work_order_items')->whereNotNull('bon_out_item_id')->pluck('bon_out_item_id'))
            ->update(['unit_price' => null]);
    }

    public function down(): void
    {
        //
    }
};
