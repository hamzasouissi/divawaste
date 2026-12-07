<?php

namespace Tests\Feature\Upcycling;

use App\Modules\Catalog\Models\WasteType;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\BusinessEventNotification;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Models\Zone;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\Support\CompanyModules;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The catalogue of upcycled products: a tote bag made of cotton offcuts, shown to buyers by a secret link, and the
 * request of a shop that becomes a client order.
 */
class CatalogueTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private User $member;

    private string $token;

    private string $zone;

    private string $offcuts;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default', 'local'));
        $this->seed([ReferenceDataSeeder::class, AuthorizationSeeder::class]);
        $this->company = $this->makeCompany();
        $this->site = $this->makeSite($this->company, 'SFX');
        $this->member = $this->makeMember($this->company, ['client_admin' => null]);
        $this->token = $this->tokenFor($this->member, $this->company);
        CompanyModules::set($this->company, ['upcycling' => true]);
        [$this->zone, $this->offcuts] = $this->tenant()->runAs($this->company, fn () => [
            Zone::query()->create(['code' => 'COUPE', 'site_id' => $this->site->id, 'zone_type_id' => DB::table('zone_types')->value('id'), 'name' => 'Coupe'])->ulid,
            WasteType::query()->create(['code' => 'CHUTES', 'name' => 'Chutes de coton', 'waste_family_id' => DB::table('waste_families')->value('id'), 'is_hazardous' => false,
                'default_unit_id' => DB::table('units')->where('code', 'kg')->value('id'), 'activated_at' => now()])->ulid,
        ]);
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withToken($this->token)->json($method, '/api/v1/'.$uri, $data);
    }

    private function public(string $method, string $uri, array $data = [])
    {
        return $this->withoutToken()->json($method, '/api/v1/public/catalogue/'.$uri, $data);
    }

    /**
     * A bag of 0.4 kg of offcuts, 10 made from a 4 kg lot of cotton: in stock.
     *
     * @return array<string, mixed>
     */
    private function bags(): array
    {
        $bag = $this->api('POST', 'upcycling/articles', ['reference' => 'TOTE-01', 'name' => 'Tote bag en chutes de coton',
            'inputs' => [['waste_type' => $this->offcuts, 'kg_per_piece' => '0.4']]])->assertCreated()->json('data');
        $order = $this->api('POST', 'upcycling/orders', ['order_number' => 'UP-001', 'article' => $bag['ulid'], 'quantity_planned' => 10])->assertCreated()->json('data');
        $lot = $this->api('POST', 'lots', ['site' => $this->site->ulid, 'zone' => $this->zone, 'waste_type' => $this->offcuts, 'net_weight_kg' => '4',
            'composition' => [['material' => 'CO', 'pct' => 100]]])->assertCreated()->json('data');
        $this->api('POST', "upcycling/orders/{$order['ulid']}/lots", ['lots' => [['lot' => $lot['ulid']]]])->assertCreated();
        $this->api('POST', "production/manufacturing-orders/{$order['ulid']}/produced-lots", ['lot_number' => 'TOTE-L1', 'quantity' => 10, 'produced_on' => now()->toDateString()])->assertCreated();

        return $bag;
    }

    private function photo(): UploadedFile
    {
        // A 1×1 PNG.
        return UploadedFile::fake()->createWithContent('bag.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    }

    public function test_a_published_sheet_is_shown_to_buyers_by_the_link_once_the_catalogue_is_public(): void
    {
        $bag = $this->bags();
        $this->api('POST', 'upcycling/articles', ['reference' => 'POCHE', 'name' => 'Pochette', 'inputs' => [['waste_type' => $this->offcuts, 'kg_per_piece' => '0.1']]])->assertCreated();

        $catalogue = $this->api('GET', 'upcycling/catalogue')->assertOk()->json('data');
        $product = collect($catalogue['products'])->firstWhere('article.reference', 'TOTE-01');
        // What DivaWaste knows of it before any sheet: 10 in stock, all cotton, all waste.
        $this->assertSame([null, 10, 'CO 100%', '4.000', '0.4000'], [$product['sheet'], $product['in_stock'], $product['composition'], $product['upcycled_kg'], $product['waste_kg_per_piece']]);
        $this->assertEquals(100, $product['recycled_content_pct']);
        $this->assertFalse($catalogue['is_public']);
        $this->public('GET', $catalogue['token'])->assertNotFound();

        $this->api('PUT', "upcycling/catalogue/products/{$bag['ulid']}", ['is_published' => true, 'title' => 'Tote bag Coton recyclé', 'description' => 'Cousu à Sfax.',
            'price' => '12.5', 'currency_code' => $this->company->currency_code, 'min_quantity' => 50])->assertOk();
        $photo = $this->api('POST', "upcycling/catalogue/products/{$bag['ulid']}/photos", ['file' => $this->photo()])->assertCreated()->json('data.photos.0.ulid');
        $this->withToken($this->token)->get("/api/v1/upcycling/catalogue/photos/{$photo}")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->api('PUT', 'upcycling/catalogue', ['is_public' => true, 'title' => 'Nos produits upcyclés', 'contact_email' => 'ventes@example.test'])->assertOk();

        $page = $this->public('GET', $catalogue['token'])->assertOk()->json('data');
        $this->assertSame('Nos produits upcyclés', $page['title']);
        // Only the published sheet, without what is the company's own.
        $this->assertSame(['Tote bag Coton recyclé'], array_column($page['products'], 'title'));
        $this->assertSame(['12.500', 10, 50, ['Chutes de coton']], [$page['products'][0]['price'], $page['products'][0]['in_stock'], $page['products'][0]['min_quantity'], $page['products'][0]['waste_types']]);
        $this->assertArrayNotHasKey('reference', $page['products'][0]);
        $this->public('GET', "{$catalogue['token']}/photos/{$photo}")->assertOk()->assertHeader('Content-Type', 'image/png');

        // Unpublished: its photos are no longer served.
        $this->api('PUT', "upcycling/catalogue/products/{$bag['ulid']}", ['is_published' => false])->assertOk();
        $this->public('GET', "{$catalogue['token']}/photos/{$photo}")->assertNotFound();
        $this->assertSame([], $this->public('GET', $catalogue['token'])->json('data.products'));

        // A new link: the old one stops working. Without the module, no page at all.
        $new = $this->api('POST', 'upcycling/catalogue/link')->assertOk()->json('data.token');
        $this->public('GET', $catalogue['token'])->assertNotFound();
        $this->public('GET', $new)->assertOk();
        CompanyModules::set($this->company->refresh(), ['upcycling' => false]);
        $this->public('GET', $new)->assertNotFound();
    }

    public function test_a_buyer_request_tells_the_company_and_becomes_a_client_order(): void
    {
        Notification::fake();
        $bag = $this->bags();
        $this->api('PUT', "upcycling/catalogue/products/{$bag['ulid']}", ['is_published' => true, 'price' => '12.5', 'currency_code' => $this->company->currency_code])->assertOk();
        $token = $this->api('PUT', 'upcycling/catalogue', ['is_public' => true])->assertOk()->json('data.token');

        // A robot fills the hidden field: answered as if received, nothing kept.
        $this->public('POST', "{$token}/requests", ['name' => 'Bot', 'email' => 'bot@example.test', 'website' => 'http://spam.test'])->assertCreated();
        $this->public('POST', "{$token}/requests", ['product' => $bag['ulid'], 'name' => 'Salma Ben Ali', 'company' => 'Boutique Verte', 'email' => 'salma@example.test',
            'quantity' => 100, 'message' => 'Avec notre logo ?', 'lang' => 'fr'])->assertCreated();

        Notification::assertSentTo($this->member, BusinessEventNotification::class,
            fn (BusinessEventNotification $notification) => $notification->type === 'upcycling.catalogue_request' && $notification->params['buyer'] === 'Salma Ben Ali (Boutique Verte)');
        $requests = $this->api('GET', 'upcycling/catalogue/requests')->assertOk()->json('data');
        $this->assertSame([['Salma Ben Ali', 'new', 100, 'TOTE-01']], array_map(fn ($r) => [$r['buyer_name'], $r['status'], $r['quantity'], $r['article']['reference']], $requests));
        $this->assertSame(1, $this->api('GET', 'upcycling/catalogue')->json('data.new_requests'));

        $done = $this->api('POST', "upcycling/catalogue/requests/{$requests[0]['ulid']}/order", ['new_client' => ['code' => 'BVERTE', 'name' => 'Boutique Verte'],
            'order_number' => 'CMD-CAT-1', 'quantity' => 100, 'unit_price' => '12.5', 'currency_code' => $this->company->currency_code])->assertCreated()->json('data');

        $this->assertSame(['converted', 'CMD-CAT-1'], [$done['status'], $done['customer_order']['order_number']]);
        $order = $this->api('GET', "production/orders/{$done['customer_order']['ulid']}")->assertOk()->json('data');
        $this->assertSame('Boutique Verte', $order['client']['name']);
        $this->assertSame('salma@example.test', DB::table('production_clients')->where('code', 'BVERTE')->value('email'));
        $this->api('POST', "upcycling/catalogue/requests/{$requests[0]['ulid']}/order", ['new_client' => ['code' => 'X', 'name' => 'X'], 'order_number' => 'CMD-CAT-2', 'quantity' => 1])
            ->assertConflict()->assertJsonPath('code', 'CATALOGUE_REQUEST_CONVERTED');
    }

    public function test_requests_and_sheets_stay_with_their_company(): void
    {
        $bag = $this->bags();
        $token = $this->api('PUT', 'upcycling/catalogue', ['is_public' => true])->assertOk()->json('data.token');
        // Asking about a product that is not published is refused.
        $this->public('POST', "{$token}/requests", ['product' => $bag['ulid'], 'name' => 'A', 'email' => 'a@example.test'])->assertStatus(422);

        $other = $this->makeCompany();
        $this->token = $this->tokenFor($this->makeMember($other, ['client_admin' => null]), $other);
        CompanyModules::set($other, ['upcycling' => true]);
        $this->assertSame([], $this->api('GET', 'upcycling/catalogue')->assertOk()->json('data.products'));
        $this->api('PUT', "upcycling/catalogue/products/{$bag['ulid']}", ['is_published' => true])->assertNotFound();
        $this->assertNotSame($token, $this->api('GET', 'upcycling/catalogue')->json('data.token'));
    }
}
