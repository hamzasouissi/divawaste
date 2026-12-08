<?php

namespace Tests\Feature\Production;

use App\Modules\Tenancy\Models\Company;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * A company with a full ERP looks its OFs up by article and by the period they started in.
 */
class ManufacturingOrderFiltersTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    public function test_the_ofs_of_an_article_and_of_a_period(): void
    {
        $this->seed([ReferenceDataSeeder::class, AuthorizationSeeder::class]);
        $company = $this->makeCompany();
        $this->makeSite($company, 'SFX');
        $token = $this->tokenFor($this->makeMember($company, ['client_admin' => null]), $company);
        $csv = "OF,Article,Quantité,Début,Fin\nOF-1,JEAN-501,10,01/09/2026,\nOF-2,JEAN-501,10,15/10/2026,\nOF-3,CHEMISE-7,10,20/09/2026,\nOF-4,CHEMISE-7,10,,05/09/2026\n";
        $this->withToken($token)->post('/api/v1/production/imports/run', ['target' => 'manufacturing_orders', 'file' => UploadedFile::fake()->createWithContent('of.csv', $csv),
            'mapping' => ['order_number' => 0, 'article' => 1, 'quantity_planned' => 2, 'started_on' => 3, 'finished_on' => 4]], ['Accept' => 'application/json'])->assertOk();
        $jean = DB::table('articles')->where('company_id', $company->id)->where('reference', 'JEAN-501')->value('ulid');
        $numbers = fn (array $query) => collect($this->withToken($token)->getJson('/api/v1/production/manufacturing-orders?'.http_build_query($query))->assertOk()->json('data'))
            ->pluck('order_number')->sort()->values()->all();

        $this->assertSame(['OF-1', 'OF-2'], $numbers(['article' => $jean]));
        // September: the three started in it, and the one never started that ended in it.
        $this->assertSame(['OF-1', 'OF-3', 'OF-4'], $numbers(['from' => '2026-09-01', 'to' => '2026-09-30']));
        $this->assertSame(['OF-1'], $numbers(['article' => $jean, 'to' => '2026-09-30']));
    }
}
