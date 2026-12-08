<?php

namespace Tests\Feature\Production;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The page of a client and the page of a supplier: what each weighs in the production, the amounts only for who may see money.
 */
class PartnerPagesTest extends TestCase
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
        $this->makeSite($this->company, 'SFX');
        $this->admin = $this->makeMember($this->company, ['client_admin' => null]);

        $this->import('suppliers', "Code,Nom\nF1,Tissage du Nord\nF2,Autre\n", ['code' => 0, 'name' => 1]);
        $this->import('clients', "Code,Nom\nC1,Maison Dupont\nC2,Autre client\n", ['code' => 0, 'name' => 1]);
        // 150 cm × 200 g/m²: a metre weighs 0.3 kg.
        $this->import('materials', "Réf,Nom,Unité,Laize,Grammage,Fournisseur\nTIS-01,Popeline,m,150,200,F1\nTIS-02,Toile,m,150,200,F2\n",
            ['reference' => 0, 'name' => 1, 'unit' => 2, 'width_cm' => 3, 'grammage_gsm' => 4, 'supplier' => 5]);
        $this->import('received_lots', "Matière,Lot,Fournisseur,Date,Quantité,Prix\nTIS-01,L1,F1,02/03/2026,100,4\nTIS-01,L2,F1,10/04/2026,50,4\nTIS-02,L3,F2,10/04/2026,80,3\n",
            ['material' => 0, 'batch_number' => 1, 'supplier' => 2, 'received_on' => 3, 'batch_quantity' => 4, 'unit_price' => 5]);
        $this->import('manufacturing_orders', "OF,Article,Client,Quantité,Début\nOF-1,JEAN-501,C1,100,05/03/2026\nOF-2,JEAN-501,C1,50,12/04/2026\nOF-3,VESTE-9,C2,10,12/04/2026\n",
            ['order_number' => 0, 'article' => 1, 'client' => 2, 'quantity_planned' => 3, 'started_on' => 4]);
        $this->import('consumptions', "OF,Matière,Quantité\nOF-1,TIS-01,60\nOF-2,TIS-01,30\nOF-3,TIS-02,8\n", ['manufacturing_order' => 0, 'material' => 1, 'consumed_quantity' => 2]);
        // 10 layers of 2 m at 80 %: 20 m, 6 kg of fabric, 1.2 kg of waste.
        $this->import('spreads', "OF,Tissu,Longueur,Couches,Efficience,Date\nOF-1,TIS-01,2,10,80,06/03/2026\n",
            ['manufacturing_order' => 0, 'material' => 1, 'length_m' => 2, 'layers_planned' => 3, 'layers_done' => 3, 'efficiency_pct' => 4, 'cut_on' => 5]);
        $this->import('produced_lots', "Lot,OF,Quantité,Date,Statut\nP1,OF-1,98,20/03/2026,livré\n", ['lot_number' => 0, 'manufacturing_order' => 1, 'quantity' => 2, 'produced_on' => 3, 'status' => 4]);
    }

    /** @param array<string, int> $mapping */
    private function import(string $target, string $csv, array $mapping): void
    {
        $done = $this->withToken($this->tokenFor($this->admin, $this->company))->post('/api/v1/production/imports/run',
            ['target' => $target, 'file' => UploadedFile::fake()->createWithContent("{$target}.csv", $csv), 'mapping' => $mapping], ['Accept' => 'application/json'])
            ->assertOk()->json('data');
        $this->assertSame([], $done['errors'], $target);
    }

    private function page(string $kind, string $code, ?User $user = null): array
    {
        $ulid = DB::table($kind === 'clients' ? 'production_clients' : 'production_suppliers')->where('code', $code)->value('ulid');

        return $this->withToken($this->tokenFor($user ?? $this->admin, $this->company))->getJson("/api/v1/production/{$kind}/{$ulid}")->assertOk()->json('data');
    }

    public function test_the_page_of_a_client_adds_up_its_ofs(): void
    {
        $page = $this->page('clients', 'C1');
        $s = $page['summary'];

        $this->assertSame('Maison Dupont', $page['party']['name']);
        $this->assertSame([2, 1, 150, 98, 98], [$s['orders'], $s['articles'], $s['pieces_planned'], $s['pieces_produced'], $s['pieces_delivered']]);
        $this->assertSame(['6.000', '1.200', '20.0'], [$s['fabric_kg'], $s['cutting_waste_kg'], $s['waste_pct']]);
        $this->assertSame(['OF-2', 'OF-1'], array_column($page['orders'], 'order_number'));
        $this->assertSame([['JEAN-501', 2, 150]], array_map(fn ($a) => [$a['reference'], $a['orders'], $a['pieces_planned']], $page['articles']));
        // March: started, cut and delivered; April: started.
        $this->assertSame(['2026-03', '2026-04'], array_column($page['monthly'], 'month'));
        $this->assertSame([1, 98, '1.200'], [$page['monthly'][0]['orders_started'], $page['monthly'][0]['pieces_delivered'], $page['monthly'][0]['cutting_waste_kg']]);
        // 90 m at 4: what its OFs consumed cost 360.
        $this->assertSame('360.000', $s['money']['material_cost']);
    }

    public function test_the_page_of_a_supplier_follows_its_deliveries(): void
    {
        $page = $this->page('suppliers', 'F1');
        $s = $page['summary'];

        $this->assertSame([1, 2, 2, '2026-03-02', '2026-04-10'], [$s['materials'], $s['received_lots'], $s['orders'], $s['first_received_on'], $s['last_received_on']]);
        // 90 m × 0.3 kg; the spread of OF-1 laid in its fabric.
        $this->assertSame(['27.000', '6.000', '1.200'], [$s['consumed_kg'], $s['fabric_kg'], $s['cutting_waste_kg']]);
        $this->assertSame('600.000', $s['money']['purchase_value']);
        $this->assertSame([['TIS-01', 2, '150.000', '90.000']], array_map(fn ($m) => [$m['reference'], $m['lots'], $m['received'], $m['consumed']], $page['materials']));
        $this->assertSame(['L2', 'L1'], array_column($page['batches'], 'batch_number'));
        $this->assertSame([['2026-03', 1, '400.000'], ['2026-04', 1, '200.000']], array_map(fn ($m) => [$m['month'], $m['lots'], $m['purchase_value']], $page['monthly']));
    }

    public function test_who_may_not_see_money_sees_no_amount(): void
    {
        $viewer = $this->makeMember($this->company, ['environment_manager' => null]);
        DB::table('role_has_permissions')->where('permission_id', DB::table('permissions')->where('name', 'production.finance.view')->value('id'))
            ->where('role_id', DB::table('roles')->whereNull('company_id')->where('name', 'environment_manager')->value('id'))->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $client = $this->page('clients', 'C1', $viewer);
        $supplier = $this->page('suppliers', 'F1', $viewer);
        $this->assertSame([null, null, 150], [$client['summary']['money'], $client['orders'][0]['total_cost'], $client['summary']['pieces_planned']]);
        $this->assertSame([null, null, null], [$supplier['summary']['money'], $supplier['materials'][0]['purchase_value'], $supplier['batches'][0]['purchase_value']]);
    }
}
