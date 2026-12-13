<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CategoryAnalysisApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_subcategory_under_a_system_category_and_inherit_its_type(): void
    {
        $user = User::factory()->create();
        $mobility = $this->systemCategory('Mobilität', 'expense');

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/categories', [
            'name' => 'Werkstatt',
            'parent_id' => $mobility->id,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('category.parent_id', $mobility->id);
        $response->assertJsonPath('category.category_type', 'expense');
    }

    public function test_subcategories_are_limited_to_one_level_and_same_visibility(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $mobility = $this->systemCategory('Mobilität', 'expense');
        $foreignParent = Category::query()->create([
            'user_id' => $otherUser->id,
            'name' => 'Fremd',
            'slug' => 'fremd',
            'category_type' => 'expense',
            'is_system' => false,
            'sort_order' => 1,
        ]);

        Sanctum::actingAs($user);

        $child = $this->postJson('/api/categories', ['name' => 'Tanken', 'parent_id' => $mobility->id])->assertCreated();

        $this->postJson('/api/categories', ['name' => 'Enkel', 'parent_id' => $child->json('category.id')])
            ->assertUnprocessable();

        $this->postJson('/api/categories', ['name' => 'Fremdes Kind', 'parent_id' => $foreignParent->id])
            ->assertUnprocessable();

        $parentWithChild = $this->postJson('/api/categories', ['name' => 'Eigene Gruppe'])->assertCreated();
        $this->postJson('/api/categories', ['name' => 'Unter', 'parent_id' => $parentWithChild->json('category.id')])
            ->assertCreated();

        $this->patchJson('/api/categories/' . $parentWithChild->json('category.id'), [
            'parent_id' => $mobility->id,
        ])->assertUnprocessable();
    }

    public function test_drilldown_aggregates_years_subcategories_and_counterparties(): void
    {
        [$user, $account, $mobility, $werkstatt, $tanken, $gehalt] = $this->seedAnalysisData();

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/analysis/categories/' . $mobility->id);

        $response->assertOk();
        $response->assertJsonPath('summary.total', '300.00');
        $response->assertJsonPath('summary.count', 3);
        $response->assertJsonPath('years.0.year', 2024);
        $response->assertJsonPath('years.0.total', '200.00');
        $response->assertJsonPath('years.1.year', 2025);
        $response->assertJsonPath('years.1.total', '100.00');
        $response->assertJsonPath('years.0.subcategories.' . $werkstatt->id, '200.00');
        $response->assertJsonPath('years.1.subcategories.direct', '80.00');
        $response->assertJsonPath('months.0.values.2', '200.00');
        $response->assertJsonCount(2, 'subcategories');
        $response->assertJsonPath('top_counterparties.0.name', 'Werkstatt Müller');
        $response->assertJsonPath('subcategories.0.id', $tanken->id);
        $response->assertJsonPath('subcategories.1.id', $werkstatt->id);
    }

    public function test_transactions_can_be_filtered_by_subcategory_amount_and_exported_as_csv(): void
    {
        [$user, $account, $mobility, $werkstatt] = $this->seedAnalysisData();

        Sanctum::actingAs($user);

        $this->getJson('/api/analysis/categories/' . $mobility->id . '/transactions?subcategory_id=' . $werkstatt->id)
            ->assertOk()
            ->assertJsonPath('summary.count', 1)
            ->assertJsonPath('summary.total', '200.00');

        $this->getJson('/api/analysis/categories/' . $mobility->id . '/transactions?min_amount=100')
            ->assertJsonPath('summary.count', 1);

        $this->getJson('/api/analysis/categories/' . $mobility->id . '/transactions?from=2025-01-01&to=2025-12-31')
            ->assertJsonPath('summary.count', 2);

        $csv = $this->get('/api/analysis/categories/' . $mobility->id . '/export?from=2024-01-01');

        $csv->assertOk();
        $csv->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $content = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFDatum;Hauptkategorie;Unterkategorie", $content);
        $this->assertStringContainsString('2024-03-10;Mobilität;Werkstatt;-200,00;"DKB Girokonto";"Werkstatt Müller";', $content);
    }

    public function test_other_users_cannot_open_a_private_category_analysis(): void
    {
        [$owner, , $mobility] = $this->seedAnalysisData();
        $stranger = User::factory()->create();

        Sanctum::actingAs($stranger);

        $this->getJson('/api/analysis/categories/' . $mobility->id)->assertOk();

        $ownCategory = Category::query()->create([
            'user_id' => $owner->id,
            'name' => 'Privat',
            'slug' => 'privat-test',
            'category_type' => 'expense',
            'is_system' => false,
            'sort_order' => 1,
        ]);

        $this->getJson('/api/analysis/categories/' . $ownCategory->id)->assertNotFound();
    }

    public function test_derive_command_turns_named_rules_into_subcategories_and_moves_splits(): void
    {
        [$user, $account, $mobility] = $this->seedAnalysisData();

        $rule = CategoryRule::query()->create([
            'user_id' => $user->id,
            'category_id' => $mobility->id,
            'name' => 'Parken',
            'pattern' => 'parkhaus',
            'match_field' => 'counterparty',
            'priority' => 140,
            'is_active' => true,
        ]);

        $transaction = Transaction::query()->create([
            'account_id' => $account->id,
            'booking_date' => '2025-02-02',
            'amount' => '-60.00',
            'currency' => 'EUR',
            'direction' => 'debit',
            'counterparty_name' => 'Parkhaus Mitte',
            'transaction_hash' => hash('sha256', 'parken-split'),
            'source_system' => 'csv',
        ]);

        TransactionSplit::query()->create([
            'transaction_id' => $transaction->id,
            'category_id' => $mobility->id,
            'category_rule_id' => $rule->id,
            'amount' => '-60.00',
            'split_type' => 'manual',
            'sort_order' => 0,
        ]);

        $this->artisan('categories:derive-from-rules')->assertSuccessful();

        // Trockenlauf: nichts darf sich ändern.
        $this->assertDatabaseMissing('categories', ['name' => 'Parken', 'parent_id' => $mobility->id]);
        $this->assertSame($mobility->id, $rule->fresh()->category_id);

        $this->artisan('categories:derive-from-rules', ['--apply' => true])->assertSuccessful();

        $child = Category::query()->where('name', 'Parken')->where('parent_id', $mobility->id)->first();

        $this->assertNotNull($child);
        $this->assertSame($child->id, $rule->fresh()->category_id);
        $this->assertSame($child->id, TransactionSplit::query()->where('category_rule_id', $rule->id)->value('category_id'));
    }

    public function test_derive_command_skips_transfer_categories(): void
    {
        [$user, , $mobility] = $this->seedAnalysisData();

        $transfer = $this->systemCategory('Interner Transfer', 'transfer');

        CategoryRule::query()->create([
            'user_id' => $user->id,
            'category_id' => $transfer->id,
            'name' => 'Interner Transfer',
            'pattern' => 'umbuchung',
            'match_field' => 'both',
            'priority' => 100,
            'is_active' => true,
        ]);

        $this->artisan('categories:derive-from-rules', ['--apply' => true])->assertSuccessful();

        $this->assertDatabaseMissing('categories', ['name' => 'Interner Transfer', 'parent_id' => $transfer->id]);
        $this->assertDatabaseMissing('categories', ['user_id' => $user->id, 'name' => 'Interner Transfer']);
    }

    /**
     * @return array{0: User, 1: Account, 2: Category, 3: Category, 4: Category, 5: Category}
     */
    private function seedAnalysisData(): array
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'user_id' => $user->id,
            'name' => 'DKB Girokonto',
            'account_type' => 'checking_account',
            'institution' => 'DKB',
            'currency' => 'EUR',
        ]);

        $mobility = $this->systemCategory('Mobilität', 'expense');
        $gehalt = $this->systemCategory('Gehalt', 'income');

        $werkstatt = Category::query()->create([
            'user_id' => $user->id,
            'parent_id' => $mobility->id,
            'name' => 'Werkstatt',
            'slug' => 'werkstatt',
            'category_type' => 'expense',
            'is_system' => false,
            'sort_order' => 10,
        ]);

        $tanken = Category::query()->create([
            'user_id' => $user->id,
            'parent_id' => $mobility->id,
            'name' => 'Tanken',
            'slug' => 'tanken',
            'category_type' => 'expense',
            'is_system' => false,
            'sort_order' => 20,
        ]);

        $this->bookWithSplit($account, '2024-03-10', '-200.00', 'Werkstatt Müller', $werkstatt);
        $this->bookWithSplit($account, '2025-05-02', '-80.00', 'Hauptkategorie-Buchung', $mobility);
        $this->bookWithSplit($account, '2025-06-02', '-20.00', 'Tankstelle X', $tanken);
        $this->bookWithSplit($account, '2025-06-01', '500.00', 'Arbeitgeber', $gehalt);

        return [$user, $account, $mobility, $werkstatt, $tanken, $gehalt];
    }

    private function systemCategory(string $name, string $type): Category
    {
        return Category::query()->create([
            'user_id' => null,
            'name' => $name,
            'slug' => str($name)->slug()->toString(),
            'category_type' => $type,
            'is_system' => true,
            'sort_order' => 1,
        ]);
    }

    private function bookWithSplit(Account $account, string $date, string $amount, string $counterparty, Category $category): void
    {
        $transaction = Transaction::query()->create([
            'account_id' => $account->id,
            'booking_date' => $date,
            'amount' => $amount,
            'currency' => 'EUR',
            'direction' => (float) $amount < 0 ? 'debit' : 'credit',
            'counterparty_name' => $counterparty,
            'transaction_hash' => hash('sha256', $date . $amount . $counterparty),
            'source_system' => 'csv',
        ]);

        TransactionSplit::query()->create([
            'transaction_id' => $transaction->id,
            'category_id' => $category->id,
            'amount' => $amount,
            'split_type' => 'manual',
            'sort_order' => 0,
        ]);
    }
}
