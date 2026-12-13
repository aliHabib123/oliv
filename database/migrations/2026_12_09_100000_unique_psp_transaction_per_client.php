<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.13: one PSP payment belongs to one checkout session. Existing duplicates keep the earliest
 * row as is; later rows get a "#dup-<id>" suffix (the original id is kept in psp_session_data, so
 * down() restores it). No row is deleted.
 */
return new class extends Migration
{
    private const ORIGINAL_KEY = 'original_psp_transaction_id';

    public function up(): void
    {
        $duplicates = DB::table('payment_transactions')
            ->select('tenant_id', 'psp_type', 'psp_transaction_id')
            ->whereNotNull('psp_transaction_id')
            ->groupBy('tenant_id', 'psp_type', 'psp_transaction_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $group) {
            $rows = DB::table('payment_transactions')
                ->where('tenant_id', $group->tenant_id)
                ->where('psp_type', $group->psp_type)
                ->where('psp_transaction_id', $group->psp_transaction_id)
                ->orderBy('id')
                ->get(['id', 'psp_session_data']);

            foreach ($rows->slice(1) as $row) {
                $suffix = "#dup-{$row->id}";
                $data = json_decode($row->psp_session_data ?? 'null', true) ?: [];
                $data[self::ORIGINAL_KEY] = $group->psp_transaction_id;

                DB::table('payment_transactions')->where('id', $row->id)->update([
                    'psp_transaction_id' => substr($group->psp_transaction_id, 0, 255 - strlen($suffix)).$suffix,
                    'psp_session_data' => json_encode($data),
                ]);
            }

            Log::warning('Migration: PSP payment recorded on more than one transaction, later ones renamed', [
                'tenant_id' => $group->tenant_id,
                'psp_type' => $group->psp_type,
                'kept_transaction_id' => $rows->first()->id,
                'renamed_transaction_ids' => $rows->slice(1)->pluck('id')->values()->all(),
            ]);
        }

        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->unique(['tenant_id', 'psp_type', 'psp_transaction_id'], 'uniq_pt_psp_transaction');
        });
    }

    public function down(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->dropUnique('uniq_pt_psp_transaction');
        });

        DB::table('payment_transactions')->where('psp_transaction_id', 'like', '%#dup-%')->orderBy('id')->each(function ($row) {
            $data = json_decode($row->psp_session_data ?? 'null', true) ?: [];

            if (! isset($data[self::ORIGINAL_KEY])) {
                return;
            }

            $original = $data[self::ORIGINAL_KEY];
            unset($data[self::ORIGINAL_KEY]);

            DB::table('payment_transactions')->where('id', $row->id)->update([
                'psp_transaction_id' => $original,
                'psp_session_data' => json_encode($data),
            ]);
        });
    }
};
