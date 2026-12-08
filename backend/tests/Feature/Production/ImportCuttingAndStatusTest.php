<?php

namespace Tests\Feature\Production;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Company;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * What an ERP knows of the cutting room and of where its OFs stand: the status of each OF, the pieces of each size,
 * and the spreads (matelas) laid, imported like the rest, read twice without doubling anything.
 */
class ImportCuttingAndStatusTest extends TestCase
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
        $this->import('materials', "Référence,Désignation,Unité,Laize\nTIS-01,Popeline,m,150\nBTN-01,Bouton,piece,\n", ['reference' => 0, 'name' => 1, 'unit' => 2, 'width_cm' => 3]);
        $this->import('manufacturing_orders', "OF,Article,Quantité,Début\nOF-1,JEAN-501,300,01/09/2026\n", ['order_number' => 0, 'article' => 1, 'quantity_planned' => 2, 'started_on' => 3]);
    }

    /** @return array<string, mixed> */
    private function import(string $target, string $csv, array $mapping): array
    {
        return $this->withToken($this->tokenFor($this->admin, $this->company))->post('/api/v1/production/imports/run',
            ['target' => $target, 'file' => UploadedFile::fake()->createWithContent("{$target}.csv", $csv), 'mapping' => $mapping], ['Accept' => 'application/json'])
            ->assertOk()->json('data');
    }

    public function test_the_status_the_erp_gives_wins_over_the_dates(): void
    {
        // Started, but the ERP says it is finished: completed, without an end date.
        $done = $this->import('manufacturing_orders', "OF,Article,Quantité,Début,Statut\nOF-1,JEAN-501,300,01/09/2026,terminé\nOF-2,JEAN-501,50,,en cours\n",
            ['order_number' => 0, 'article' => 1, 'quantity_planned' => 2, 'started_on' => 3, 'status' => 4]);

        $this->assertSame([], $done['errors']);
        $this->assertSame(['OF-1' => 'completed', 'OF-2' => 'in_progress'], DB::table('production_orders')->where('company_id', $this->company->id)->orderBy('order_number')->pluck('status', 'order_number')->all());
        $refused = $this->import('manufacturing_orders', "OF,Article,Quantité,Statut\nOF-3,JEAN-501,10,bientôt\n", ['order_number' => 0, 'article' => 1, 'quantity_planned' => 2, 'status' => 3]);
        $this->assertCount(1, $refused['errors']);
    }

    public function test_the_sizes_of_an_of_make_its_size_run_and_its_planned_quantity(): void
    {
        $done = $this->import('of_sizes', "OF,Taille,Quantité\nOF-1,M,120\nOF-1,S,80\nOF-1,L,100\n", ['manufacturing_order' => 0, 'size' => 1, 'quantity' => 2]);

        $this->assertSame([3, [], ['sizes' => 3]], [$done['created'], $done['errors'], $done['also_created']]);
        $of = DB::table('production_orders')->where('order_number', 'OF-1')->first();
        // In the order the sizes became the company's, each once; the OF plans their total.
        $this->assertSame([['size' => 'M', 'quantity' => 120], ['size' => 'S', 'quantity' => 80], ['size' => 'L', 'quantity' => 100]], json_decode($of->size_quantities, true));
        $this->assertSame(300, (int) $of->quantity_planned);

        // Read again: nothing changes; one quantity changed: that size only.
        $again = $this->import('of_sizes', "OF,Taille,Quantité\nOF-1,M,120\nOF-1,s,90\n", ['manufacturing_order' => 0, 'size' => 1, 'quantity' => 2]);
        $this->assertSame([0, 1, 1], [$again['created'], $again['updated'], $again['unchanged']]);
        $this->assertSame(310, (int) DB::table('production_orders')->where('order_number', 'OF-1')->value('quantity_planned'));
        $this->assertSame(3, DB::table('sizes')->where('company_id', $this->company->id)->count());
    }

    public function test_an_order_per_of_carries_the_price_and_its_currency(): void
    {
        // The ERP's selling price of an OF: an order of its own, in the currency of the invoices; the OF names it.
        $done = $this->import('orders', 'Commande,Client,Article,Quantité,Prix,Date,Devise
CMD-OF-1,MAISON,JEAN-501,300,12.5,01/09/2026,eur
',
            ['order_number' => 0, 'client' => 1, 'article' => 2, 'quantity' => 3, 'unit_price' => 4, 'ordered_on' => 5, 'currency' => 6]);
        $this->assertSame([], $done['errors']);
        $this->import('manufacturing_orders', 'OF,Article,Quantité,Commande
OF-1,JEAN-501,300,CMD-OF-1
', ['order_number' => 0, 'article' => 1, 'quantity_planned' => 2, 'customer_order' => 3]);

        $order = DB::table('customer_orders')->where('order_number', 'CMD-OF-1')->first();
        $this->assertSame(['EUR', '12.5000'], [$order->currency_code, (string) DB::table('customer_order_lines')->where('customer_order_id', $order->id)->value('unit_price')]);
        $this->assertSame((int) $order->id, (int) DB::table('production_orders')->where('order_number', 'OF-1')->value('customer_order_id'));
        $refused = $this->import('orders', 'Commande,Client,Article,Quantité,Devise
CMD-2,MAISON,JEAN-501,1,XYZ
', ['order_number' => 0, 'client' => 1, 'article' => 2, 'quantity' => 3, 'currency' => 4]);
        $this->assertCount(1, $refused['errors']);
    }

    public function test_an_estimated_grammage_never_replaces_a_given_one(): void
    {
        $mapping = ['reference' => 0, 'grammage_gsm' => 1, 'grammage_estimated' => 2];
        $grammage = fn () => DB::table('raw_materials')->where('reference', 'TIS-01')->first(['grammage_gsm', 'grammage_estimated']);

        $this->import('materials', 'Référence,Grammage,Estimé
TIS-01,250,oui
', $mapping);
        $this->assertEquals(['250.00', 1], array_values((array) $grammage()));
        // Given: it replaces the estimate. Estimated again: the given one stays.
        $this->import('materials', 'Référence,Grammage,Estimé
TIS-01,180,non
', $mapping);
        $this->import('materials', 'Référence,Grammage,Estimé
TIS-01,250,oui
', $mapping);
        $this->assertEquals(['180.00', 0], array_values((array) $grammage()));

        // Saved from its form as it was, an estimate stays one; changed, it is the fabric's.
        DB::table('raw_materials')->where('reference', 'TIS-01')->update(['grammage_gsm' => 250, 'grammage_estimated' => true]);
        $ulid = DB::table('raw_materials')->where('reference', 'TIS-01')->value('ulid');
        $material = $this->withToken($this->tokenFor($this->admin, $this->company))->getJson("/api/v1/production/materials/{$ulid}")->assertOk()->json('data');
        $this->assertTrue($material['grammage_estimated']);
        $save = fn (string $gsm) => $this->withToken($this->tokenFor($this->admin, $this->company))->putJson("/api/v1/production/materials/{$ulid}",
            ['reference' => 'TIS-01', 'name' => 'Popeline', 'unit' => 'm', 'width_cm' => '150', 'grammage_gsm' => $gsm])->assertOk()->json('data.grammage_estimated');
        $this->assertTrue($save('250'));
        $this->assertFalse($save('240'));
    }

    public function test_spreads_are_laid_on_the_cutting_tab_once_each(): void
    {
        $file = "OF,Tissu,Longueur,Plis,Laize,Date,Matelas\nOF-1,TIS-01,2.35,40,150,14/09/2026,MTL-1\nOF-1,TIS-01,1.8,20,146,15/09/2026,MTL-2\nOF-1,BTN-01,1,1,,15/09/2026,MTL-3\n";
        $mapping = ['manufacturing_order' => 0, 'material' => 1, 'length_m' => 2, 'layers_planned' => 3, 'layers_done' => 3, 'width_cm' => 4, 'cut_on' => 5, 'external_reference' => 6];
        $done = $this->import('spreads', $file, $mapping);

        // A button is no fabric: refused. The others take the company's efficiency, and a laize only when it is their own.
        $this->assertSame(2, $done['created']);
        $this->assertSame([4], array_column($done['errors'], 'line'));
        $spreads = DB::table('cutting_spreads')->where('company_id', $this->company->id)->orderBy('external_reference')->get();
        $this->assertSame([['MTL-1', '2.350', 40, 40, null, '2026-09-14'], ['MTL-2', '1.800', 20, 20, '146.00', '2026-09-15']],
            $spreads->map(fn ($s) => [$s->external_reference, $s->length_m, (int) $s->layers_planned, (int) $s->layers_done, $s->width_cm, $s->cut_on])->all());
        $this->assertNotNull($spreads[0]->efficiency_pct);

        // The same file again: the same spreads, not new ones.
        $again = $this->import('spreads', $file, $mapping);
        $this->assertSame([0, 0, 2], [$again['created'], $again['updated'], $again['unchanged']]);
        $this->assertSame(2, DB::table('cutting_spreads')->where('company_id', $this->company->id)->count());

        // The cutting of the OF reads them: the fabric laid, 40 × 2.35 + 20 × 1.8 m.
        $of = $this->withToken($this->tokenFor($this->admin, $this->company))->getJson('/api/v1/production/manufacturing-orders/'.DB::table('production_orders')->where('order_number', 'OF-1')->value('ulid'))
            ->assertOk()->json('data');
        $this->assertCount(2, $of['cutting']['fabrics'][0]['spreads']);
    }
}
