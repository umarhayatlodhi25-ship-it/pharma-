<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class InvoiceNumberService
{
    /**
     * Generate a collision-free, sequential invoice or reference number
     * using database row-level locking inside a transaction.
     *
     * Format: {PREFIX}-YYYYMMDD-{0001} (e.g. INV-20261129-0001)
     */
    public function nextNumber(string $prefix = 'INV', ?string $date = null): string
    {
        $prefix = strtoupper(trim($prefix));
        $seqDate = $date ?: now()->toDateString();
        $dateStamp = str_replace('-', '', $seqDate);

        $nextSeq = DB::transaction(function () use ($prefix, $seqDate) {
            $row = DB::table('invoice_sequences')
                ->where('prefix', $prefix)
                ->where('sequence_date', $seqDate)
                ->lockForUpdate()
                ->first();

            if (!$row) {
                try {
                    DB::table('invoice_sequences')->insert([
                        'prefix' => $prefix,
                        'sequence_date' => $seqDate,
                        'current_number' => 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    return 1;
                } catch (QueryException $e) {
                    // Another concurrent client inserted the row first; lock and increment it
                    $row = DB::table('invoice_sequences')
                        ->where('prefix', $prefix)
                        ->where('sequence_date', $seqDate)
                        ->lockForUpdate()
                        ->first();
                }
            }

            $next = ((int) $row->current_number) + 1;
            DB::table('invoice_sequences')
                ->where('id', $row->id)
                ->update([
                    'current_number' => $next,
                    'updated_at' => now(),
                ]);

            return $next;
        });

        return sprintf('%s-%s-%04d', $prefix, $dateStamp, $nextSeq);
    }
}

