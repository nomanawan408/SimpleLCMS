<?php

namespace App\Support;

use App\Models\Firm;
use App\Models\Invoice;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for invoice numbers.
 *
 * The old flow computed a candidate and only bumped the firm sequence after
 * the invoice was written, which left a window where two concurrent creates
 * could pick the same number (the unique index then rejected one). `claim()`
 * locks the firm row and advances the sequence before returning, so the
 * number is reserved for the duration of the caller's transaction.
 *
 * `peek()` is for display only (the create form preview) and never consumes
 * a number.
 */
class InvoiceNumberGenerator
{
    public static function peek(string $firmId, ?CarbonInterface $date = null): string
    {
        $firm = Firm::find($firmId);

        return self::candidate($firmId, $firm, $date);
    }

    public static function claim(string $firmId, ?CarbonInterface $date = null): string
    {
        return DB::transaction(function () use ($firmId, $date) {
            $firm = Firm::whereKey($firmId)->lockForUpdate()->first();
            $number = self::candidate($firmId, $firm, $date);

            if ($firm) {
                $prefix = self::prefix($firm, $date);
                $sequence = (int) substr($number, strlen($prefix));
                if ($sequence > (int) $firm->invoice_sequence) {
                    $firm->update(['invoice_sequence' => $sequence]);
                }
            }

            return $number;
        });
    }

    private static function candidate(string $firmId, ?Firm $firm, ?CarbonInterface $date): string
    {
        $prefix = self::prefix($firm, $date);

        // Start from the stored sequence, but never below the highest number
        // already issued for this prefix (the sequence can lag after imports,
        // manual edits or deletions).
        $sequence = (int) ($firm?->invoice_sequence ?? 0);
        $highest = self::highestIssued($firmId, $prefix);
        if ($highest >= $sequence) {
            $sequence = $highest;
        }

        $candidate = $prefix.self::format($sequence + 1);
        while (Invoice::where('firm_id', $firmId)->where('invoice_number', $candidate)->exists()) {
            $sequence++;
            $candidate = $prefix.self::format($sequence + 1);
        }

        return $candidate;
    }

    private static function prefix(?Firm $firm, ?CarbonInterface $date): string
    {
        $year = ($date ?? now())->year;

        return ($firm?->invoice_prefix ?: 'INV')."-{$year}-";
    }

    private static function highestIssued(string $firmId, string $prefix): int
    {
        return Invoice::where('firm_id', $firmId)
            ->where('invoice_number', 'like', $prefix.'%')
            ->pluck('invoice_number')
            ->map(function (string $number) use ($prefix) {
                $suffix = substr($number, strlen($prefix));

                return ctype_digit($suffix) ? (int) $suffix : 0;
            })
            ->max() ?? 0;
    }

    private static function format(int $sequence): string
    {
        return str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }
}
