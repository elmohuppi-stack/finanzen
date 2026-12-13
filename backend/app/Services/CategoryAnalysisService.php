<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Support\TransactionCashflow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Auswertung einer Hauptkategorie über alle Jahre: Buchungen werden wie im Dashboard
 * über die erste Split-Kategorie zugeordnet, danach nach Hauptkategorie und Unterkategorie gruppiert.
 */
class CategoryAnalysisService
{
    /**
     * @param array{from?: ?string, to?: ?string, account_id?: ?int, subcategory_id?: ?int, min_amount?: ?float, max_amount?: ?float, query?: ?string} $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(User $user, int $groupCategoryId, array $filters = []): Collection
    {
        $query = Transaction::query()
            ->visibleInCashflow()
            ->whereHas('account', fn($accountQuery) => $accountQuery->where('user_id', $user->id))
            ->with(['account:id,name', 'splits.category.parent:id,name,parent_id']);

        if (! empty($filters['from'])) {
            $query->whereDate('booking_date', '>=', $filters['from']);
        }

        if (! empty($filters['to'])) {
            $query->whereDate('booking_date', '<=', $filters['to']);
        }

        if (! empty($filters['account_id'])) {
            $query->where('account_id', (int) $filters['account_id']);
        }

        $search = mb_strtolower(trim((string) ($filters['query'] ?? '')));
        $subcategoryId = isset($filters['subcategory_id']) ? (int) $filters['subcategory_id'] : null;
        $minAmount = isset($filters['min_amount']) ? (float) $filters['min_amount'] : null;
        $maxAmount = isset($filters['max_amount']) ? (float) $filters['max_amount'] : null;

        return $query
            ->orderByDesc('booking_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn(Transaction $transaction): ?array => $this->toRow($transaction))
            ->filter(function (?array $row) use ($groupCategoryId, $subcategoryId, $minAmount, $maxAmount, $search): bool {
                if ($row === null || $row['group_id'] !== $groupCategoryId) {
                    return false;
                }

                if ($subcategoryId !== null && $row['subcategory_id'] !== $subcategoryId) {
                    return false;
                }

                $absolute = abs($row['amount']);

                if ($minAmount !== null && $absolute < $minAmount) {
                    return false;
                }

                if ($maxAmount !== null && $absolute > $maxAmount) {
                    return false;
                }

                if ($search !== '' && ! str_contains(mb_strtolower($row['search_text']), $search)) {
                    return false;
                }

                return true;
            })
            ->map(fn(array $row): array => collect($row)->except('search_text', 'group_id')->all())
            ->values();
    }

    /**
     * Aggregiert die Zeilen für die Drilldown-Ansicht.
     *
     * @param Collection<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public function summarize(Collection $rows, ?Category $category): array
    {
        $byYear = [];
        $byMonth = [];
        $counterparties = [];

        foreach ($rows as $row) {
            $year = (int) $row['year'];
            $month = (int) $row['month'];
            $absolute = round(abs($row['amount']), 2);
            $subKey = $row['subcategory_id'] !== null ? (string) $row['subcategory_id'] : 'direct';

            $byYear[$year]['year'] = $year;
            $byYear[$year]['total'] = round(($byYear[$year]['total'] ?? 0) + $absolute, 2);
            $byYear[$year]['count'] = ($byYear[$year]['count'] ?? 0) + 1;
            $byYear[$year]['subcategories'][$subKey] = round(($byYear[$year]['subcategories'][$subKey] ?? 0) + $absolute, 2);

            $byMonth[$year][$month] = round(($byMonth[$year][$month] ?? 0) + $absolute, 2);

            $counterpartyName = $row['counterparty_name'] ?: ($row['description'] ?: 'Buchung');
            $counterparties[$counterpartyName]['name'] = $counterpartyName;
            $counterparties[$counterpartyName]['total'] = round(($counterparties[$counterpartyName]['total'] ?? 0) + $absolute, 2);
            $counterparties[$counterpartyName]['count'] = ($counterparties[$counterpartyName]['count'] ?? 0) + 1;
        }

        ksort($byYear);
        ksort($byMonth);

        $total = round($rows->sum(fn(array $row): float => abs($row['amount'])), 2);
        $monthsCovered = $rows->map(fn(array $row): string => sprintf('%04d-%02d', $row['year'], $row['month']))->unique()->count();

        $counterpartyList = array_values($counterparties);
        usort($counterpartyList, fn(array $a, array $b): int => $b['total'] <=> $a['total']);

        return [
            'category' => $category ? [
                'id' => $category->id,
                'name' => $category->name,
                'color' => $category->color,
                'category_type' => $category->category_type,
            ] : null,
            'summary' => [
                'total' => number_format($total, 2, '.', ''),
                'count' => $rows->count(),
                'months_with_bookings' => $monthsCovered,
                'average_per_month' => $monthsCovered > 0 ? number_format($total / $monthsCovered, 2, '.', '') : '0.00',
            ],
            'years' => collect($byYear)->values()->map(fn(array $year): array => [
                'year' => $year['year'],
                'total' => number_format($year['total'], 2, '.', ''),
                'count' => $year['count'],
                'subcategories' => collect($year['subcategories'])
                    ->map(fn(float $value): string => number_format($value, 2, '.', ''))
                    ->all(),
            ])->all(),
            'months' => collect($byMonth)->map(fn(array $months, int $year): array => [
                'year' => $year,
                'values' => collect(range(1, 12))->map(fn(int $month): string => number_format($months[$month] ?? 0, 2, '.', ''))->all(),
            ])->values()->all(),
            'top_counterparties' => array_slice(array_map(fn(array $entry): array => [
                'name' => $entry['name'],
                'total' => number_format($entry['total'], 2, '.', ''),
                'count' => $entry['count'],
            ], $counterpartyList), 0, 15),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function toRow(Transaction $transaction): ?array
    {
        $primarySplit = $transaction->splits
            ->sortBy('sort_order')
            ->first(fn(TransactionSplit $split): bool => $split->category !== null);

        $category = $primarySplit?->category;
        $amount = TransactionCashflow::amountFor($transaction);

        if ($category === null || $amount == 0.0) {
            return null;
        }

        $isSubcategory = $category->parent_id !== null;
        $group = $isSubcategory ? $category->parent : $category;
        $bookingDate = CarbonImmutable::parse((string) $transaction->booking_date);

        return [
            'id' => $transaction->id,
            'booking_date' => $bookingDate->toDateString(),
            'year' => (int) $bookingDate->format('Y'),
            'month' => (int) $bookingDate->format('n'),
            'counterparty_name' => $transaction->counterparty_name,
            'description' => $transaction->description,
            'account_id' => $transaction->account_id,
            'account_name' => $transaction->account?->name,
            'amount' => round($amount, 2),
            'group_id' => $group?->id,
            'group_name' => $group?->name,
            'subcategory_id' => $isSubcategory ? $category->id : null,
            'subcategory_name' => $isSubcategory ? $category->name : null,
            'search_text' => implode(' ', array_filter([
                $transaction->counterparty_name,
                $transaction->description,
                $category->name,
            ])),
        ];
    }
}
