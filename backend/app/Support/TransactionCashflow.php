<?php

namespace App\Support;

use App\Models\Transaction;

/**
 * Berechnet den Cashflow-Betrag einer Buchung: Bei Bargeldabhebungen mit Cashback
 * zählt nur der Anteil, der nicht als Bargeld ausgezahlt wurde.
 */
final class TransactionCashflow
{
    public static function amountFor(Transaction $transaction): float
    {
        if ($transaction->is_hidden_from_cashflow) {
            return 0.0;
        }

        $amount = (float) $transaction->amount;
        $cashWithdrawalAmount = self::cashWithdrawalAmount($transaction);

        if ($cashWithdrawalAmount > 0 && $amount < 0 && abs($amount) > $cashWithdrawalAmount) {
            return $amount + $cashWithdrawalAmount;
        }

        return $amount;
    }

    public static function cashWithdrawalAmount(Transaction $transaction): float
    {
        $metadataAmount = data_get($transaction->metadata, 'cash_withdrawal_amount');

        if (is_numeric($metadataAmount)) {
            return round((float) $metadataAmount, 2);
        }

        $description = (string) ($transaction->description ?? '');

        if (preg_match('/bargeldausz(?:ahlung)?\.?\s*([0-9]{1,3}(?:\.[0-9]{3})*,[0-9]{2}|[0-9]+,[0-9]{2}|[0-9]+)/iu', $description, $matches) !== 1) {
            return 0.0;
        }

        $normalized = str_replace(['.', ','], ['', '.'], $matches[1]);

        return is_numeric($normalized) ? round((float) $normalized, 2) : 0.0;
    }
}
