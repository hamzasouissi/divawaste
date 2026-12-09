<?php

namespace Tests\Feature\Production;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Waste\Support\LotCost;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * A workshop "à façon" in dinars that sells in euros: the client's fabric costs it nothing, the thread it buys is
 * estimated at its last purchase price, and the euro sale and subcontracting count in dinars at the company's rate.
 */
class CurrenciesAndClientMaterialsTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([ReferenceDataSeeder::class, AuthorizationSeeder::class]);
        $this->company = $this->makeCompany();
        $this->makeSite($this->company, 'MAH');
        $this->admin = $this->makeMember($this->company, ['client_admin' => null]);
    }

    /** @return array<string, mixed> */
    private function import(string $target, string $csv, array $mapping): array
    {
        return $this->withToken($this->tokenFor($this->admin, $this->company))->post('/api/v1/production/imports/run',
            ['target' => $target, 'file' => UploadedFile::fake()->createWithContent("{$target}.csv", $csv), 'mapping' => $mapping], ['Accept' => 'application/json'])
            ->assertOk()->json('data');
    }

    private function as(User $user): self
    {
        return $this->withToken($this->tokenFor($user, $this->company));
    }

    /** An OF of 100 pieces made: 50 m of the client's fabric, 10 m of thread, sold 10 € a piece, 100 € of subcontracting. */
    private function workshop(): string
    {
        $done = $this->import('materials', "Référence,Désignation,Unité,Client,Prix,Devise,Date\nTIS-CLI,Denim du client,m,oui,,,\nFIL-01,Fil polyester,m,non,4,EUR,02/03/2026\n",
            ['reference' => 0, 'name' => 1, 'unit' => 2, 'supplied_by_client' => 3, 'reference_price' => 4, 'reference_price_currency' => 5, 'reference_price_on' => 6]);
        $this->assertSame([2, []], [$done['created'], $done['errors']]);
        $this->import('articles', "Article,Matière,Conso\nJEAN-1,TIS-CLI,0.5\nJEAN-1,FIL-01,0.1\n", ['reference' => 0, 'material' => 1, 'quantity_per_piece' => 2]);
        $this->import('orders', "Commande,Client,Article,Qté,PU,Date,Devise\nCMD-1,MAISON,JEAN-1,100,10,10/03/2026,EUR\n",
            ['order_number' => 0, 'client' => 1, 'article' => 2, 'quantity' => 3, 'unit_price' => 4, 'ordered_on' => 5, 'currency' => 6]);
        $this->import('manufacturing_orders', "OF,Article,Prévu,Produit,Commande,Début\nOF-1,JEAN-1,100,100,CMD-1,11/03/2026\n",
            ['order_number' => 0, 'article' => 1, 'quantity_planned' => 2, 'quantity_produced' => 3, 'customer_order' => 4, 'started_on' => 5]);
        $this->import('consumptions', "OF,Matière,Qté\nOF-1,TIS-CLI,50\nOF-1,FIL-01,10\n", ['manufacturing_order' => 0, 'material' => 1, 'consumed_quantity' => 2]);
        $this->import('expenses', "OF,Pièce,Libellé,Montant,Date,Devise\nOF-1,SST-1,Sous-traitance,100,20/03/2026,EUR\n",
            ['manufacturing_order' => 0, 'reference' => 1, 'description' => 2, 'amount' => 3, 'incurred_on' => 4, 'currency' => 5]);

        return (string) DB::table('production_orders')->where('order_number', 'OF-1')->value('ulid');
    }

    /** @return array<string, mixed> */
    private function finance(string $of): array
    {
        $data = $this->as($this->admin)->getJson("/api/v1/production/manufacturing-orders/{$of}")->assertOk()->json('data');

        return $data['finance'] + ['materials' => $data['materials']];
    }

    public function test_without_a_rate_euros_are_left_out_and_with_one_the_gain_is_given(): void
    {
        $of = $this->workshop();

        // No rate: the thread priced in euros is unknown, the euro sale and expense are left out.
        $finance = $this->finance($of);
        $this->assertSame('TND', $finance['currency']);
        $this->assertNull($finance['gain']['amount']);
        $this->assertSame(['order_currency', 'unknown_material_cost', 'expense_currency'], $finance['gain']['missing']);
        $client = collect($finance['materials'])->firstWhere('reference', 'TIS-CLI');
        $this->assertSame([true, '0.000', 'client'], [$client['supplied_by_client'], $client['cost'], $client['lines'][0]['basis']]);

        // 1 EUR = 3.2 TND: everything is known.
        $this->as($this->admin)->postJson('/api/v1/company/exchange-rates', ['base_currency' => 'EUR', 'quote_currency' => 'TND', 'rate' => '3.2', 'valid_from' => '2026-01-01'])
            ->assertCreated()->assertJsonPath('data.rate', '3.2');
        $finance = $this->finance($of);
        $thread = collect($finance['materials'])->firstWhere('reference', 'FIL-01');
        $this->assertSame(['reference', '12.8000', '128.000'], [$thread['lines'][0]['basis'], $thread['lines'][0]['unit_cost'], $thread['cost']]);
        $this->assertSame(['known' => '0.000', 'estimated' => '128.000', 'total' => '128.000', 'complete' => true, 'unknown_lines' => 0], $finance['material_cost']);
        $this->assertSame(['320.000', 1, 0], [$finance['expenses']['total'], $finance['expenses']['converted'], $finance['expenses']['excluded']]);
        $this->assertSame(['32.0000', 'EUR', '3.20000000', '10.0000'],
            [$finance['revenue']['unit_price'], $finance['revenue']['order_currency'], $finance['revenue']['exchange_rate'], $finance['revenue']['source_unit_price']]);
        // 100 × 32 − (0 + 128 + 320).
        $this->assertSame(['3200.000', '448.000', '2752.000', true, []],
            [$finance['gain']['revenue'], $finance['gain']['cost'], $finance['gain']['amount'], $finance['gain']['estimated'], $finance['gain']['missing']]);
    }

    public function test_a_rate_is_read_both_ways_and_by_its_date(): void
    {
        $of = $this->workshop();
        // Kept as 1 TND = 0.3125 EUR until March, then 1 TND = 0.25 EUR: the sale of 10 March takes the first, the expense of the 20th the second.
        $this->as($this->admin)->postJson('/api/v1/company/exchange-rates', ['base_currency' => 'TND', 'quote_currency' => 'EUR', 'rate' => '0.3125', 'valid_from' => '2026-01-01'])->assertCreated();
        $this->as($this->admin)->postJson('/api/v1/company/exchange-rates', ['base_currency' => 'TND', 'quote_currency' => 'EUR', 'rate' => '0.25', 'valid_from' => '2026-03-15'])->assertCreated();

        $finance = $this->finance($of);
        $this->assertSame(['32.0000', '400.000'], [$finance['revenue']['unit_price'], $finance['expenses']['total']]);
    }

    public function test_rates_are_kept_by_who_changes_the_company_and_read_by_who_sees_the_money(): void
    {
        $viewer = $this->makeMember($this->company, ['management_viewer' => null]);
        $operator = $this->makeMember($this->company, ['workshop_operator' => null]);
        $rate = $this->as($this->admin)->postJson('/api/v1/company/exchange-rates', ['base_currency' => 'EUR', 'quote_currency' => 'TND', 'rate' => '3.358', 'valid_from' => '2024-12-23'])
            ->assertCreated()->json('data.ulid');
        // The same pair the same day twice, or a currency against itself: refused.
        $this->as($this->admin)->postJson('/api/v1/company/exchange-rates', ['base_currency' => 'EUR', 'quote_currency' => 'TND', 'rate' => '3.4', 'valid_from' => '2024-12-23'])->assertJsonValidationErrors('valid_from');
        $this->as($this->admin)->postJson('/api/v1/company/exchange-rates', ['base_currency' => 'EUR', 'quote_currency' => 'EUR', 'rate' => '1', 'valid_from' => '2025-01-01'])->assertJsonValidationErrors('base_currency');

        $this->as($viewer)->getJson('/api/v1/company/exchange-rates')->assertOk()->assertJsonPath('data.0.rate', '3.358')->assertJsonPath('meta.currency', 'TND');
        $this->as($viewer)->postJson('/api/v1/company/exchange-rates', ['base_currency' => 'USD', 'quote_currency' => 'TND', 'rate' => '3', 'valid_from' => '2025-01-01'])->assertForbidden();
        $this->as($operator)->getJson('/api/v1/company/exchange-rates')->assertForbidden();

        $this->as($this->admin)->putJson("/api/v1/company/exchange-rates/{$rate}", ['base_currency' => 'EUR', 'quote_currency' => 'TND', 'rate' => '3.4', 'valid_from' => '2024-12-23'])
            ->assertOk()->assertJsonPath('data.rate', '3.4');
        $this->as($this->admin)->deleteJson("/api/v1/company/exchange-rates/{$rate}")->assertNoContent();
        $this->assertSame(0, DB::table('exchange_rates')->count());
    }

    public function test_an_erp_sends_its_rates_and_never_replaces_one_typed_for_the_same_day(): void
    {
        $mapping = ['currency' => 0, 'rate' => 1, 'quote_currency' => 2, 'valid_from' => 3];
        $done = $this->import('exchange_rates', "Devise,Taux,En,Date\nEUR,\"3,358\",TND,23/12/2024\n", $mapping);
        $this->assertSame([1, []], [$done['created'], $done['errors']]);
        $this->assertSame([0, 0, 1], array_values(array_intersect_key($this->import('exchange_rates', "Devise,Taux,En,Date\nEUR,\"3,358\",TND,23/12/2024\n", $mapping), array_flip(['created', 'updated', 'unchanged']))));

        DB::table('exchange_rates')->update(['source' => 'manual', 'rate' => '3.4']);
        $this->import('exchange_rates', "Devise,Taux,En,Date\nEUR,\"3,358\",TND,23/12/2024\n", $mapping);
        $this->assertSame('3.40000000', (string) DB::table('exchange_rates')->value('rate'));

        $refused = $this->import('exchange_rates', "Devise,Taux\nTND,1\n", ['currency' => 0, 'rate' => 1]);
        $this->assertCount(1, $refused['errors']);
    }

    public function test_a_reference_price_typed_in_divawaste_stays_and_the_waste_of_a_client_material_costs_nothing(): void
    {
        $this->workshop();
        $thread = DB::table('raw_materials')->where('reference', 'FIL-01')->first();
        $this->assertSame(['4.000000', 'EUR', 'import'], [(string) $thread->reference_price, $thread->reference_price_currency, $thread->reference_price_source]);

        $material = $this->as($this->admin)->getJson("/api/v1/production/materials/{$thread->ulid}")->assertOk()->json('data');
        $payload = ['reference' => 'FIL-01', 'name' => 'Fil polyester', 'unit' => 'm', 'reference_price' => '13.5', 'reference_price_currency' => 'TND'];
        $this->as($this->admin)->putJson("/api/v1/production/materials/{$material['ulid']}", $payload)->assertOk()
            ->assertJsonPath('data.reference_price', '13.5000')->assertJsonPath('data.reference_price_source', 'entered')->assertJsonPath('data.reference_unit_cost', '13.5000');
        $this->import('materials', "Référence,Prix,Devise\nFIL-01,4,EUR\n", ['reference' => 0, 'reference_price' => 1, 'reference_price_currency' => 2]);
        $this->assertSame('13.500000', (string) DB::table('raw_materials')->where('reference', 'FIL-01')->value('reference_price'));

        $client = (int) DB::table('raw_materials')->where('reference', 'TIS-CLI')->value('id');
        $cost = LotCost::of(['company_id' => $this->company->id, 'raw_material_id' => $client, 'material_quantity' => '2.4', 'net_weight_kg' => '1.2']);
        $this->assertSame(['client', '0.000', 'TND'], [$cost['cost_basis'], $cost['material_value'], $cost['cost_currency_code']]);
        // The thread, bought but never received in a priced lot: its reference price.
        $cost = LotCost::of(['company_id' => $this->company->id, 'raw_material_id' => (int) $thread->id, 'material_quantity' => '2']);
        $this->assertSame(['reference', '27.000', 'TND'], [$cost['cost_basis'], $cost['material_value'], $cost['cost_currency_code']]);
    }
}
