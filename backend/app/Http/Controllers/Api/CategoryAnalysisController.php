<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Services\CategoryAnalysisService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CategoryAnalysisController extends Controller
{
    public function __construct(private readonly CategoryAnalysisService $analysis) {}

    public function show(Request $request, int $categoryId): JsonResponse
    {
        $category = $this->findVisibleCategory($request, $categoryId);
        $filters = $this->filters($request);
        $rows = $this->analysis->rows($request->user(), $category->id, $filters);

        return response()->json(array_merge(
            $this->analysis->summarize($rows, $category),
            ['subcategories' => $this->subcategories($request, $category)],
        ));
    }

    public function transactions(Request $request, int $categoryId): JsonResponse
    {
        $category = $this->findVisibleCategory($request, $categoryId);
        $rows = $this->analysis->rows($request->user(), $category->id, $this->filters($request));

        return response()->json([
            'transactions' => $rows->values(),
            'summary' => [
                'total' => number_format($rows->sum(fn(array $row): float => abs($row['amount'])), 2, '.', ''),
                'count' => $rows->count(),
            ],
        ]);
    }

    public function export(Request $request, int $categoryId): StreamedResponse|Response
    {
        $category = $this->findVisibleCategory($request, $categoryId);
        $rows = $this->analysis->rows($request->user(), $category->id, $this->filters($request));

        $fileName = 'ausgaben-' . str($category->name)->slug() . '-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            // UTF-8-BOM, damit Excel die Umlaute richtig liest.
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Datum', 'Hauptkategorie', 'Unterkategorie', 'Betrag', 'Konto', 'Gegenpartei', 'Verwendungszweck'], ';');

            foreach ($rows as $row) {
                fputcsv($output, [
                    $row['booking_date'],
                    $row['group_name'],
                    $row['subcategory_name'] ?? '',
                    number_format($row['amount'], 2, ',', ''),
                    $row['account_name'],
                    $row['counterparty_name'],
                    $row['description'],
                ], ';');
            }

            fclose($output);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'account_id' => ['nullable', 'integer'],
            'subcategory_id' => ['nullable', 'integer'],
            'min_amount' => ['nullable', 'numeric', 'min:0'],
            'max_amount' => ['nullable', 'numeric', 'min:0'],
            'query' => ['nullable', 'string', 'max:120'],
        ]);

        return $validated;
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function subcategories(Request $request, Category $category): array
    {
        return Category::query()
            ->where('parent_id', $category->id)
            ->where(fn($query) => $query->whereNull('user_id')->orWhere('user_id', $request->user()->id))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn(Category $child): array => ['id' => $child->id, 'name' => $child->name])
            ->values()
            ->all();
    }

    private function findVisibleCategory(Request $request, int $categoryId): Category
    {
        return Category::query()
            ->where('id', $categoryId)
            ->whereNull('parent_id')
            ->where(fn($query) => $query->whereNull('user_id')->orWhere('user_id', $request->user()->id))
            ->firstOrFail();
    }
}
