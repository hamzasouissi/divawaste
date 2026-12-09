<?php

namespace Tests\Feature\Production;

use App\Modules\Catalog\Models\WasteType;
use App\Modules\Identity\Models\User;
use App\Modules\Sites\Models\Zone;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Waste\Models\WasteLot;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The fabric balance of an OF (view fabric_consumption_lines, read by custom views): planned by the bill of materials and
 * by the markers, issued by the store, cut, and what the waste data says became offcuts and defects.
 */
class FabricConsumptionLinesTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    /** @param array<string, int> $mapping */
    private function import(string $target, string $csv, array $mapping): void
    {
        $done = $this->withToken($this->tokenFor($this->admin, $this->company))->post('/api/v1/production/imports/run',
            ['target' => $target, 'file' => UploadedFile::fake()->createWithContent("{$target}.csv", $csv), 'mapping' => $mapping], ['Accept' => 'application/json'])
            ->assertOk()->json('data');
        $this->assertSame([], $done['errors'], $target);
    }

    public function test_one_line_per_of_and_fabric_with_its_waste(): void
    {
        $this->seed([ReferenceDataSeeder::class, AuthorizationSeeder::class]);
        $this->company = $this->makeCompany();
        $site = $this->makeSite($this->company, 'SFX');
        $this->admin = $this->makeMember($this->company, ['client_admin' => null]);
        $this->tenant()->runAs($this->company, function () use ($site) {
            Zone::query()->create(['site_id' => $site->id, 'zone_type_id' => DB::table('zone_types')->value('id'), 'code' => 'COUPE', 'name' => 'Coupe']);
            WasteType::query()->create(['code' => 'CHUTES', 'name' => 'Chutes de coupe', 'waste_family_id' => DB::table('waste_families')->value('id'),
                'default_unit_id' => DB::table('units')->where('code', 'kg')->value('id'), 'activated_at' => now(), 'is_hazardous' => false]);
        });

        $this->import('clients', "Code,Nom\nMAC,Francital\n", ['code' => 0, 'name' => 1]);
        $this->import('materials', "Réf,Nom,Unité,Laize,Grammage\nTS140,Nepal charbon,m,140,250\nBTN,Bouton,piece,,\n",
            ['reference' => 0, 'name' => 1, 'unit' => 2, 'width_cm' => 3, 'grammage_gsm' => 4]);
        // 1.12 m of Nepal and a button per piece.
        $this->import('articles', "Réf,Nom,Client,Matière,Qté\nMAC16C,Pantalon court,MAC,TS140,1.12\nMAC16C,Pantalon court,MAC,BTN,1\n",
            ['reference' => 0, 'name' => 1, 'client' => 2, 'material' => 3, 'quantity_per_piece' => 4]);
        $this->import('manufacturing_orders', "OF,Article,Quantité,Début\n35472,MAC16C,400,01/11/2025\n", ['order_number' => 0, 'article' => 1, 'quantity_planned' => 2, 'started_on' => 3]);
        // 460 m issued for the OF out of 470 m of rolls the store delivered to the cutting room.
        $this->import('consumptions', "OF,Matière,Quantité,Livré\n35472,TS140,460,470\n35472,BTN,400,\n", ['manufacturing_order' => 0, 'material' => 1, 'consumed_quantity' => 2, 'delivered_quantity' => 3]);
        // Two spreads: 2.2 m × 100 layers cut, and 2 m × 10 planned, 8 cut.
        $this->import('spreads', "OF,Tissu,Longueur,Prévues,Faites,Date\n35472,TS140,2.2,100,100,03/11/2025\n35472,TS140,2,10,8,04/11/2025\n",
            ['manufacturing_order' => 0, 'material' => 1, 'length_m' => 2, 'layers_planned' => 3, 'layers_done' => 4, 'cut_on' => 5]);
        // An offcut of 3 m (1.05 kg) and a defect of 1.5 m.
        $this->import('waste_lots', "Site,Type,OF,Matière,Quantité,Unité,Réf\nSFX,CHUTES,35472,TS140,3,m,C1\nSFX,CHUTES,35472,TS140,1.5,m,D1\n",
            ['site' => 0, 'waste_type' => 1, 'manufacturing_order' => 2, 'material' => 3, 'material_quantity' => 4, 'material_unit' => 5, 'external_reference' => 6]);
        $reason = $this->withToken($this->tokenFor($this->admin, $this->company))->postJson('/api/v1/scrap-reasons', ['code' => 'DEF', 'label' => 'Défaut tissu'])->assertCreated()->json('data');
        $this->tenant()->runAs($this->company, fn () => WasteLot::query()->where('extra_attributes->import_reference', 'D1')
            ->update(['scrap_reason_id' => DB::table('scrap_reasons')->where('ulid', $reason['ulid'])->value('id')]));

        // The button is no fabric: one line, the Nepal of OF 35472.
        $line = DB::table('fabric_consumption_lines')->sole();
        $this->assertSame([DB::table('production_clients')->where('code', 'MAC')->value('id'), 400], [(int) $line->production_client_id, (int) $line->pieces_planned]);
        $this->assertSame(['448.000', '240.000', '236.000', 2, '460.000', '470.000', '3.000', '1.500', 2],
            [$line->planned_m, $line->marker_m, $line->cut_m, (int) $line->spreads, $line->issued_m, $line->delivered_m, $line->offcut_m, $line->defect_m, (int) $line->waste_lot_count]);
        // 3 m × 1.40 m × 250 g/m²: the offcut weighs 1.05 kg, an estimate from its fabric.
        $this->assertSame(['1.050', '0.525'], [$line->offcut_kg, $line->defect_kg]);
        $this->assertSame(['2025-11-03', '2025-11-04'], [(string) $line->first_cut_on, (string) $line->last_cut_on]);
        $this->assertSame((int) $line->production_order_id * 100000000 + (int) $line->raw_material_id, (int) $line->id);

        // The OF's own page says the same: 460 m consumed, 470 m delivered to the cutting room.
        $of = DB::table('production_orders')->where('id', $line->production_order_id)->value('ulid');
        $fabric = collect($this->withToken($this->tokenFor($this->admin, $this->company))->getJson("/api/v1/production/manufacturing-orders/{$of}")->assertOk()->json('data.materials'))
            ->firstWhere('reference', 'TS140');
        $this->assertSame(['460.000', '470.000'], [$fabric['consumed'], $fabric['delivered']]);
    }
}
