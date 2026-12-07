<?php

namespace Tests\Feature\Upcycling;

use App\Modules\Catalog\Models\WasteType;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Models\Zone;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\Support\CompanyModules;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Upcycling: a tote bag made of cotton offcuts (0.4 kg a bag). The offcuts are lots of the cutting room; the order
 * uses them, whole or in part, and they are then recovered on site.
 */
class UpcyclingTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private string $token;

    private string $zone;

    private string $offcuts;

    private string $threads;

    private string $solvents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([ReferenceDataSeeder::class, AuthorizationSeeder::class]);
        $this->company = $this->makeCompany();
        $this->site = $this->makeSite($this->company, 'SFX');
        $this->token = $this->tokenFor($this->makeMember($this->company, ['client_admin' => null]), $this->company);
        CompanyModules::set($this->company, ['upcycling' => true]);
        [$this->zone, $this->offcuts, $this->threads, $this->solvents] = $this->tenant()->runAs($this->company, fn () => [
            Zone::query()->create(['code' => 'COUPE', 'site_id' => $this->site->id, 'zone_type_id' => DB::table('zone_types')->value('id'), 'name' => 'Coupe'])->ulid,
            $this->type('CHUTES', 'Chutes de coton'),
            $this->type('FILS', 'Fils'),
            $this->type('SOLV', 'Chiffons souillés de solvant', true),
        ]);
    }

    private function type(string $code, string $name, bool $hazardous = false): string
    {
        return WasteType::query()->create(['code' => $code, 'name' => $name, 'waste_family_id' => DB::table('waste_families')->value('id'), 'is_hazardous' => $hazardous,
            'default_unit_id' => DB::table('units')->where('code', 'kg')->value('id'), 'activated_at' => now()])->ulid;
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withToken($this->token)->json($method, '/api/v1/'.$uri, $data);
    }

    /** @return array<string, mixed> */
    private function lot(string $kg, ?string $type = null, array $more = []): array
    {
        return $this->api('POST', 'lots', ['site' => $this->site->ulid, 'zone' => $this->zone, 'waste_type' => $type ?? $this->offcuts, 'net_weight_kg' => $kg] + $more)
            ->assertCreated()->json('data');
    }

    /** @return array<string, mixed> */
    private function bag(): array
    {
        return $this->api('POST', 'upcycling/articles', ['reference' => 'TOTE-01', 'name' => 'Tote bag en chutes de coton',
            'inputs' => [['waste_type' => $this->offcuts, 'kg_per_piece' => '0.4']]])->assertCreated()->json('data');
    }

    /** @return array<string, mixed> */
    private function order(int $pieces = 10): array
    {
        $bag = $this->bag();

        return $this->api('POST', 'upcycling/orders', ['order_number' => 'UP-001', 'article' => $bag['ulid'], 'quantity_planned' => $pieces])->assertCreated()->json('data');
    }

    public function test_the_module_is_off_until_switched_on_and_goes_with_production(): void
    {
        $other = $this->makeCompany();
        $this->assertFalse(CompanyModules::of($other)['upcycling']);
        $this->assertTrue(CompanyModules::of($other)['production']);

        CompanyModules::set($this->company, ['production' => false]);
        $this->assertFalse(CompanyModules::of($this->company->refresh())['upcycling']);
    }

    public function test_upcycled_articles_and_orders_are_kept_apart_from_production(): void
    {
        $order = $this->order();

        $article = $this->articleOf($order);

        // 10 bags at 0.4 kg: 4 kg of offcuts.
        $this->assertSame(['0.4000', 'CHUTES', '4.000'], [$article['waste_kg_per_piece'], $article['inputs'][0]['code'], $order['needed_kg']]);
        $this->assertSame([], $this->api('GET', 'production/articles')->assertOk()->json('data'));
        $this->assertSame([], $this->api('GET', 'production/manufacturing-orders')->assertOk()->json('data'));
        $this->assertSame(['UP-001'], array_column($this->api('GET', 'upcycling/orders')->assertOk()->json('data'), 'order_number'));
        $this->assertSame(['TOTE-01'], array_column($this->api('GET', 'upcycling/articles')->assertOk()->json('data'), 'reference'));
        // An order of production is not one here.
        $this->api('GET', 'upcycling/articles/'.$this->api('POST', 'production/articles', ['reference' => 'POLO', 'name' => 'Polo'])->json('data.ulid'))->assertNotFound();
    }

    /** @return array<string, mixed> */
    private function articleOf(array $order): array
    {
        return $this->api('GET', 'upcycling/articles/'.$order['article']['ulid'])->assertOk()->json('data');
    }

    public function test_an_order_offers_the_lots_of_its_waste_types_that_can_be_used(): void
    {
        $order = $this->order();
        $ok = $this->lot('3');
        $this->lot('2', $this->threads);
        $this->lot('1', $this->solvents);
        $this->api('POST', 'lots', ['site' => $this->site->ulid, 'zone' => $this->zone, 'waste_type' => $this->offcuts, 'quantity' => '4', 'unit' => 'piece'])->assertCreated();

        $offered = $this->api('GET', "upcycling/orders/{$order['ulid']}/available-lots")->assertOk()->json('data');
        $every = $this->api('GET', "upcycling/orders/{$order['ulid']}/available-lots?all=1")->assertOk()->json('data');

        $this->assertSame([$ok['lot_number']], array_column($offered, 'lot_number'));
        $this->assertSame([true, false], array_column($every, 'matches_recipe'));
    }

    public function test_lots_used_whole_or_in_part_are_recovered_on_site_and_traced(): void
    {
        $order = $this->order();
        $whole = $this->lot('2.5', null, ['composition' => [['material' => 'CO', 'pct' => 100]]]);
        $big = $this->lot('5', null, ['composition' => [['material' => 'CO', 'pct' => 60], ['material' => 'PES', 'pct' => 40]]]);

        $done = $this->api('POST', "upcycling/orders/{$order['ulid']}/lots", ['lots' => [['lot' => $whole['ulid']], ['lot' => $big['ulid'], 'weight_kg' => '1.5']]])
            ->assertCreated()->json('data');

        $this->assertSame(['4.000', 2, 'in_progress'], [$done['used_kg'], $done['lots_used'], $done['status']]);
        $this->assertSame([['waste_type' => $this->offcuts, 'code' => 'CHUTES', 'needed_kg' => '4.000', 'used_kg' => '4.000']],
            array_map(fn ($need) => array_intersect_key($need, array_flip(['waste_type', 'code', 'needed_kg', 'used_kg'])), $done['needs']));
        // 2.5 kg of cotton and 1.5 kg at 60 % cotton: 85 % cotton.
        $this->assertSame('CO 85% / PES 15%', $done['composition']['label']);
        $this->assertEquals(100, $done['recycled_content']['pct']);

        // The whole lot is closed as upcycled; of the big one, 1.5 kg was split off and used, 3.5 kg stay on site.
        $this->assertSame(['closed', 'upcycled', 'UP-001'], [$this->api('GET', "lots/{$whole['ulid']}")->json('data.status'),
            $this->api('GET', "lots/{$whole['ulid']}")->json('data.closed_reason'), $this->api('GET', "lots/{$whole['ulid']}")->json('data.upcycled.order_number')]);
        $this->assertSame('split', $this->api('GET', "lots/{$big['ulid']}")->json('data.closed_reason'));
        $rest = $this->api('GET', "upcycling/orders/{$order['ulid']}/available-lots")->json('data');
        $this->assertSame(['3.500'], array_column($rest, 'net_weight_kg'));

        // Recovered on site: in the register, and in the recovery rate.
        $register = collect($this->api('GET', 'register?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk()->json('data'))->keyBy('lot_number');
        $this->assertSame(['upcycling', 'UP-001'], [$register[$whole['lot_number']]['channel'], $register[$whole['lot_number']]['upcycling_order']]);
        $totals = $this->api('GET', 'dashboard?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk()->json('data.totals');
        $this->assertSame(['4.000', '4.000', '100.0'], [$totals['upcycled_kg'], $totals['recovered_kg'], $totals['recovery_rate_pct']]);
    }

    public function test_a_lot_is_used_once_on_site_weighed_and_not_hazardous(): void
    {
        $order = $this->order();
        $lot = $this->lot('2');
        $hazardous = $this->lot('1', $this->solvents);
        $use = fn (array $lines) => $this->api('POST', "upcycling/orders/{$order['ulid']}/lots", ['lots' => $lines]);

        $use([['lot' => $hazardous['ulid']]])->assertConflict()->assertJsonPath('code', 'LOT_HAZARDOUS');
        $use([['lot' => $lot['ulid'], 'weight_kg' => '2.5']])->assertConflict()->assertJsonPath('code', 'UPCYCLING_WEIGHT');
        $use([['lot' => $lot['ulid']]])->assertCreated();
        $use([['lot' => $lot['ulid']]])->assertConflict()->assertJsonPath('code', 'LOT_NOT_ON_SITE');

        $this->api('PUT', "upcycling/orders/{$order['ulid']}", ['order_number' => 'UP-001', 'article' => $order['article']['ulid'], 'quantity_planned' => 10, 'status' => 'completed'])->assertOk();
        $use([['lot' => $this->lot('1')['ulid']]])->assertConflict()->assertJsonPath('code', 'UPCYCLING_ORDER_CLOSED');
    }

    public function test_the_cost_of_an_order_counts_what_its_waste_was_worth(): void
    {
        $order = $this->order(10);
        $lot = $this->lot('4');
        // What the material of the offcuts had cost (priced by its raw material in real use).
        DB::table('waste_lots')->where('ulid', $lot['ulid'])->update(['material_value' => '12.000', 'cost_currency_code' => $this->company->currency_code]);
        $this->api('POST', "upcycling/orders/{$order['ulid']}/lots", ['lots' => [['lot' => $lot['ulid']]]])->assertCreated();
        $client = $this->api('POST', 'production/clients', ['code' => 'BIO', 'name' => 'Boutique bio'])->json('data.ulid');
        $sale = $this->api('POST', 'production/orders', ['order_number' => 'CMD-9', 'client' => $client, 'currency_code' => $this->company->currency_code,
            'lines' => [['article' => $order['article']['ulid'], 'quantity' => 10, 'unit_price' => '8']]])->assertCreated()->json('data.ulid');
        $this->api('PUT', "upcycling/orders/{$order['ulid']}", ['order_number' => 'UP-001', 'article' => $order['article']['ulid'], 'customer_order' => $sale, 'quantity_planned' => 10])->assertOk();
        $this->api('POST', "production/manufacturing-orders/{$order['ulid']}/produced-lots", ['lot_number' => 'TOTE-L1', 'quantity' => 10, 'produced_on' => now()->toDateString()])->assertCreated();
        $this->api('POST', "production/manufacturing-orders/{$order['ulid']}/expenses", ['category' => 'labour', 'description' => 'Couture', 'amount' => '30',
            'currency_code' => $this->company->currency_code, 'incurred_on' => now()->toDateString()])->assertCreated();

        $finance = $this->api('GET', "upcycling/orders/{$order['ulid']}")->assertOk()->json('data.finance');

        // 10 bags at 8: 80; 30 of sewing and 12 of offcuts: 42; 38 gained.
        $this->assertSame(['80.000', '12.000', '42.000', '38.000', 47.5], [$finance['revenue']['produced_value'], $finance['waste']['value'], $finance['waste']['total_cost'],
            $finance['waste']['gain'], $finance['waste']['margin_pct']]);
        $stats = $this->api('GET', 'upcycling/stats')->assertOk()->json('data.totals');
        $this->assertSame(['4.000', 1, 10, '12.000', '80.000'], [$stats['upcycled_kg'], $stats['lots_used'], $stats['pieces_produced'], $stats['material_value'], $stats['produced_value']]);
        $this->assertSame('0.4000', $this->api('GET', "upcycling/orders/{$order['ulid']}")->json('data.waste_kg_per_piece'));
    }
}
