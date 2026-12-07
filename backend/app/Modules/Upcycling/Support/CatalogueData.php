<?php

namespace App\Modules\Upcycling\Support;

use App\Modules\Common\Support\ReferenceCodes;
use App\Modules\Production\Models\Article;
use App\Modules\Production\Support\CuttingWaste;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Upcycling\Models\CatalogueProduct;
use App\Modules\Upcycling\Models\CatalogueRequest;
use App\Modules\Upcycling\Models\UpcyclingCatalogue;
use Illuminate\Support\Facades\DB;

/**
 * What the catalogue says of the upcycled products: the sheet the company wrote, and what DivaWaste knows of the
 * product — the pieces in stock, what it is made of, its share of recycled material, the waste it kept out of disposal.
 *
 * - The stock is what the upcycling orders of the article made and was not delivered nor cancelled.
 * - The composition is that of the lots its orders used, weighted by their weight; none used yet: unknown.
 * - The recycled content is the article's recipe: kilograms of waste in one piece against those of its other materials
 *   (a material whose weight is unknown leaves it unknown).
 *
 * The public page reads the same, without what is the company's only (references, requests, unpublished sheets).
 */
final class CatalogueData
{
    public function __construct(
        private readonly ReferenceCodes $codes,
        private readonly UpcyclingData $upcycling,
    ) {}

    /**
     * The catalogue as the company manages it.
     *
     * @return array<string, mixed>
     */
    public function catalogue(UpcyclingCatalogue $catalogue): array
    {
        return [
            'is_public' => $catalogue->is_public,
            'token' => $catalogue->token,
            'title' => $catalogue->getAttribute('title'),
            'intro' => $catalogue->getAttribute('intro'),
            'contact_email' => $catalogue->getAttribute('contact_email'),
            'contact_phone' => $catalogue->getAttribute('contact_phone'),
            'new_requests' => CatalogueRequest::query()->where('status', 'new')->count(),
        ];
    }

    /**
     * An upcycled article with its sheet (none written yet: null).
     *
     * @return array<string, mixed>
     */
    public function product(Article $article, ?CatalogueProduct $sheet = null, ?string $locale = null): array
    {
        $sheet ??= CatalogueProduct::query()->where('article_id', $article->id)->first();
        $inputs = DB::table('article_waste_inputs as i')->join('waste_types as t', 't.id', '=', 'i.waste_type_id')
            ->where('i.article_id', $article->id)->orderBy('i.id')->get(['t.name', 'i.kg_per_piece']);
        $wasteKg = bcadd((string) $inputs->reduce(fn (string $sum, $row) => bcadd($sum, (string) $row->kg_per_piece, 4), '0'), '0', 4);
        $orders = DB::table('production_orders')->where('article_id', $article->id)->where('kind', 'upcycling')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $used = $orders === [] ? collect() : $this->upcycling->used($orders)->get();

        return [
            'article' => ['ulid' => $article->ulid, 'reference' => $article->reference, 'name' => $article->name, 'is_active' => $article->is_active],
            'sheet' => $sheet === null ? null : [
                'is_published' => $sheet->is_published,
                'title' => $sheet->getAttribute('title'),
                'description' => $sheet->getAttribute('description'),
                'price' => $sheet->getAttribute('price') === null ? null : (string) $sheet->getAttribute('price'),
                'currency' => $sheet->getAttribute('currency_code'),
                'min_quantity' => $sheet->min_quantity,
                'lead_time_days' => $sheet->lead_time_days,
            ],
            'title' => $sheet?->getAttribute('title') ?: $article->name,
            'photos' => $sheet === null ? [] : $this->photos($sheet->id),
            'in_stock' => $this->stock($article->id),
            'waste_types' => $inputs->map(fn ($row) => $this->name($row->name, $locale))->values(),
            'waste_kg_per_piece' => $wasteKg,
            'recycled_content_pct' => $this->recycledContent($article->id, $wasteKg),
            'composition' => $this->upcycling->composition($used)['label'],
            // The waste its orders made into pieces so far.
            'upcycled_kg' => bcadd((string) $used->reduce(fn (string $sum, $row) => bcadd($sum, (string) $row->weight_kg, 3), '0'), '0', 3),
        ];
    }

    /**
     * The public page: who sells, what the page says, the published products of active articles.
     *
     * @return array<string, mixed>
     */
    public function public(UpcyclingCatalogue $catalogue, Company $company, string $locale): array
    {
        $sheets = CatalogueProduct::query()->where('is_published', true)
            ->whereIn('article_id', Article::query()->select('id')->where('kind', 'upcycled')->where('is_active', true))
            ->orderBy('id')->get();
        $articles = Article::query()->whereIn('id', $sheets->pluck('article_id'))->get()->keyBy('id');

        return [
            'company' => ['name' => $company->getAttribute('trade_name') ?: $company->legal_name, 'city' => $company->getAttribute('city'),
                'website' => $company->getAttribute('website'), 'has_logo' => $company->getAttribute('logo_stored_file_id') !== null],
            'title' => $catalogue->getAttribute('title'),
            'intro' => $catalogue->getAttribute('intro'),
            'contact_email' => $catalogue->getAttribute('contact_email'),
            'contact_phone' => $catalogue->getAttribute('contact_phone'),
            'products' => $sheets->filter(fn (CatalogueProduct $sheet) => isset($articles[$sheet->article_id]))
                ->map(fn (CatalogueProduct $sheet) => $this->publicProduct($this->product($articles[$sheet->article_id], $sheet, $locale)))->values(),
        ];
    }

    /**
     * A request as the company reads it.
     *
     * @return array<string, mixed>
     */
    public function request(CatalogueRequest $request): array
    {
        $article = $request->article_id === null ? null : DB::table('articles')->where('id', $request->article_id)->first(['ulid', 'reference', 'name']);
        $order = $request->getAttribute('customer_order_id') === null ? null
            : DB::table('customer_orders')->where('id', $request->getAttribute('customer_order_id'))->first(['ulid', 'order_number']);
        $sheet = $request->article_id === null ? null : DB::table('catalogue_products')->where('article_id', $request->article_id)->first(['price', 'currency_code']);
        $handler = $request->getAttribute('handled_by_user_id') === null ? null
            : DB::table('users')->where('id', $request->getAttribute('handled_by_user_id'))->first(['first_name', 'last_name']);

        return [
            'ulid' => $request->ulid,
            'status' => $request->status,
            'article' => $article === null ? null : ['ulid' => $article->ulid, 'reference' => $article->reference, 'name' => $article->name],
            'buyer_name' => $request->getAttribute('buyer_name'),
            'buyer_company' => $request->getAttribute('buyer_company'),
            'email' => $request->getAttribute('email'),
            'phone' => $request->getAttribute('phone'),
            'country_code' => $request->getAttribute('country_code'),
            'quantity' => $request->getAttribute('quantity'),
            // The price of the product in the catalogue, to start the order with.
            'price' => $sheet?->price === null ? null : (string) $sheet->price,
            'currency' => $sheet?->currency_code,
            'message' => $request->getAttribute('message'),
            'notes' => $request->getAttribute('notes'),
            'locale' => $request->getAttribute('locale'),
            'customer_order' => $order === null ? null : ['ulid' => $order->ulid, 'order_number' => $order->order_number],
            'handled_by' => $handler === null ? null : trim($handler->first_name.' '.$handler->last_name),
            'handled_at' => $request->getAttribute('handled_at')?->toIso8601ZuluString(),
            'created_at' => $request->getAttribute('created_at')?->toIso8601ZuluString(),
        ];
    }

    /**
     * Pieces made by the article's upcycling orders, not delivered nor cancelled.
     */
    public function stock(int $articleId): int
    {
        return (int) DB::table('produced_lots as p')->join('production_orders as o', 'o.id', '=', 'p.production_order_id')
            ->where('o.article_id', $articleId)->where('o.kind', 'upcycling')->where('p.status', 'produced')->sum('p.quantity');
    }

    /**
     * @return list<array{ulid: string}>
     */
    private function photos(int $sheetId): array
    {
        return DB::table('catalogue_product_photos as p')->join('stored_files as f', 'f.id', '=', 'p.stored_file_id')->whereNull('f.deleted_at')
            ->where('p.catalogue_product_id', $sheetId)->orderBy('p.position')->orderBy('p.id')
            ->pluck('f.ulid')->map(fn ($ulid) => ['ulid' => (string) $ulid])->values()->all();
    }

    /**
     * The share of waste in one piece, from the recipe: null when a material of the piece cannot be weighed.
     */
    private function recycledContent(int $articleId, string $wasteKg): ?float
    {
        if (bccomp($wasteKg, '0', 4) <= 0) {
            return null;
        }
        $other = '0';
        $rows = DB::table('article_materials as am')->join('raw_materials as m', 'm.id', '=', 'am.raw_material_id')->where('am.article_id', $articleId)
            ->get(['am.quantity_per_piece', 'm.unit_id', 'm.width_cm', 'm.grammage_gsm', 'm.unit_weight_kg']);
        foreach ($rows as $row) {
            $kg = CuttingWaste::kilograms((string) $row->quantity_per_piece, $this->codes->code('units', (int) $row->unit_id), $row->width_cm, $row->grammage_gsm, $row->unit_weight_kg);
            if ($kg === null) {
                return null;
            }
            $other = bcadd($other, $kg, 8);
        }

        return round((float) $wasteKg / ((float) $wasteKg + (float) $other) * 100, 1);
    }

    /**
     * A product as buyers see it: nothing of the article's reference, of an unpublished sheet or of the order history.
     *
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private function publicProduct(array $product): array
    {
        return [
            'id' => $product['article']['ulid'],
            'title' => $product['title'],
            'description' => $product['sheet']['description'] ?? null,
            'price' => $product['sheet']['price'] ?? null,
            'currency' => $product['sheet']['currency'] ?? null,
            'min_quantity' => $product['sheet']['min_quantity'] ?? null,
            'lead_time_days' => $product['sheet']['lead_time_days'] ?? null,
            'photos' => $product['photos'],
            'in_stock' => $product['in_stock'],
            'waste_types' => $product['waste_types'],
            'waste_kg_per_piece' => $product['waste_kg_per_piece'],
            'recycled_content_pct' => $product['recycled_content_pct'],
            'composition' => $product['composition'],
            'upcycled_kg' => $product['upcycled_kg'],
        ];
    }

    /**
     * A name stored for several languages, in the one asked (else French, else the first); a plain name as it is.
     *
     * @return string|array<string, string>
     */
    private function name(mixed $name, ?string $locale): string|array
    {
        $decoded = is_string($name) ? json_decode($name, true) : $name;
        if (! is_array($decoded)) {
            return (string) $name;
        }

        return $locale === null ? $decoded : (string) ($decoded[$locale] ?? $decoded['fr'] ?? reset($decoded));
    }
}
