<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\TransactionSplit;
use App\Services\DashboardCacheService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Macht aus benannten Regeln Unterkategorien: Eine Regel "Tanken" unter "Mobilität" wird zur
 * Unterkategorie "Tanken" unter "Mobilität". Regel und bereits zugeordnete Splits wandern mit.
 * Ohne --apply wird nur der Plan ausgegeben.
 */
class DeriveSubcategoriesFromRules extends Command
{
    protected $signature = 'categories:derive-from-rules {--apply : Änderungen tatsächlich schreiben}';

    protected $description = 'Benannte Kategorie-Regeln als Unterkategorien anlegen';

    public function handle(DashboardCacheService $dashboardCacheService): int
    {
        $apply = (bool) $this->option('apply');

        $rules = CategoryRule::query()
            ->with('category')
            ->whereNotNull('name')
            ->where('name', '!=', '')
            ->whereHas('category', fn($query) => $query->whereNull('parent_id')->where('category_type', '!=', 'transfer'))
            ->orderBy('user_id')
            ->get();

        if ($rules->isEmpty()) {
            $this->info('Keine benannten Regeln auf Hauptkategorien gefunden.');

            return self::SUCCESS;
        }

        $groups = $rules->groupBy(fn(CategoryRule $rule): string => $rule->user_id . '|' . $rule->category_id . '|' . trim((string) $rule->name));

        $this->line($apply ? 'Schreibe Änderungen.' : 'Trockenlauf: keine Änderungen. Mit --apply ausführen.');

        DB::transaction(function () use ($groups, $apply, $dashboardCacheService): void {
            foreach ($groups as $group) {
                /** @var CategoryRule $first */
                $first = $group->first();
                $parent = $first->category;
                $name = trim((string) $first->name);

                $existing = Category::query()
                    ->where('user_id', $first->user_id)
                    ->where('parent_id', $parent->id)
                    ->where('name', $name)
                    ->first();

                $splitCount = TransactionSplit::query()
                    ->whereIn('category_rule_id', $group->pluck('id'))
                    ->where('category_id', $parent->id)
                    ->count();

                $this->line(sprintf(
                    '  user=%s  %s → %s  (%d Regeln, %d Splits)%s',
                    $first->user_id,
                    $parent->name,
                    $name,
                    $group->count(),
                    $splitCount,
                    $existing ? '  [Unterkategorie existiert]' : '',
                ));

                if (! $apply) {
                    continue;
                }

                $child = $existing ?? Category::query()->create([
                    'user_id' => $first->user_id,
                    'parent_id' => $parent->id,
                    'name' => $name,
                    'slug' => $this->uniqueSlug((int) $first->user_id, $name),
                    'category_type' => $parent->category_type,
                    'color' => $parent->color,
                    'is_system' => false,
                    'sort_order' => 0,
                ]);

                CategoryRule::query()->whereIn('id', $group->pluck('id'))->update(['category_id' => $child->id]);
                $dashboardCacheService->invalidateUser((int) $first->user_id);

                TransactionSplit::query()
                    ->whereIn('category_rule_id', $group->pluck('id'))
                    ->where('category_id', $parent->id)
                    ->update(['category_id' => $child->id]);
            }
        });

        return self::SUCCESS;
    }

    private function uniqueSlug(int $userId, string $name): string
    {
        $base = Str::slug($name) ?: 'unterkategorie';
        $slug = $base;
        $suffix = 2;

        while (Category::query()->where('user_id', $userId)->where('slug', $slug)->exists()) {
            $slug = $base . '-' . $suffix++;
        }

        return $slug;
    }
}
