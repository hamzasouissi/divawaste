<?php

use App\Modules\Catalog\Models\WasteType;
use App\Modules\Common\Exceptions\BusinessRuleViolation;
use App\Modules\Identity\Authorization\AccessResolver;
use App\Modules\Production\Models\Article;
use App\Modules\Production\Models\CustomerOrder;
use App\Modules\Production\Models\ProductionClient;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\RawMaterial;
use App\Modules\Tenancy\Rules\TenantExists;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Upcycling\Actions\UseWasteLots;
use App\Modules\Upcycling\Support\UpcyclingData;
use App\Modules\Waste\Actions\LotComposition;
use App\Modules\Waste\Enums\LotStatus;
use App\Modules\Waste\Models\WasteLot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;

/*
 * Upcycling (module "upcycling"): articles the company makes out of its own waste, and the orders that make them.
 * An upcycled article is an article (kind "upcycled") whose recipe is in kilograms of waste types; an upcycling order
 * is an OF (kind "upcycling") that uses waste lots. Everything else is production's: the pieces made (produced lots),
 * the expenses, the client orders and invoices, through the production routes. Same rights as production.
 */
Route::middleware(['auth:sanctum', 'tenant'])->prefix('upcycling')->group(function () {
    $view = fn (Request $request) => abort_unless($request->user()->can('production.view'), 403);
    $manage = fn (Request $request) => abort_unless($request->user()->can('production.manage'), 403);
    $like = fn (string $value) => '%'.addcslashes($value, '%_\\').'%';
    $page = fn (Request $request) => min((int) $request->integer('per_page', 25), 200);
    $id = fn (string $model, ?string $ulid) => $ulid === null ? null : (int) $model::query()->where('ulid', strtoupper($ulid))->value('id');
    $paged = fn ($paginator, callable $row) => response()->json(['data' => collect($paginator->items())->map($row)->values(),
        'meta' => ['current_page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total(), 'last_page' => $paginator->lastPage()]]);
    // An upcycled article or an upcycling order: another article or OF is not found here.
    $upcycled = fn (Article $article) => abort_unless($article->kind === 'upcycled', 404);
    $upcycling = fn (ProductionOrder $of) => abort_unless($of->kind === 'upcycling', 404);

    /*
     * Upcycled articles: what one piece takes of each waste type (kg), and the other materials it needs.
     */
    $articleRules = fn (?Article $article = null) => [
        'reference' => ['required', 'string', 'max:60', Rule::unique('articles', 'reference')->where('company_id', app(TenantContext::class)->companyId())->ignore($article?->id)],
        'name' => ['required', 'string', 'max:191'],
        'family' => ['nullable', 'string', 'max:80'],
        'client' => ['nullable', 'string', new TenantExists(ProductionClient::class)],
        'notes' => ['nullable', 'string', 'max:1000'],
        'is_active' => ['sometimes', 'boolean'],
        'inputs' => ['required', 'array', 'min:1', 'max:20'],
        'inputs.*.waste_type' => ['required', 'string', 'distinct', new TenantExists(WasteType::class)],
        'inputs.*.kg_per_piece' => ['required', 'decimal:0,4', 'gt:0', 'lte:100000'],
        'materials' => ['sometimes', 'array', 'max:50'],
        'materials.*.material' => ['required', 'string', 'distinct', new TenantExists(RawMaterial::class)],
        'materials.*.quantity_per_piece' => ['required', 'decimal:0,4', 'gt:0'],
    ];
    $saveArticle = fn (Article $article, array $input) => DB::transaction(function () use ($article, $input, $id) {
        $article->fill(['reference' => trim($input['reference']), 'name' => trim($input['name']), 'family' => $input['family'] ?? null, 'kind' => 'upcycled',
            'production_client_id' => $id(ProductionClient::class, $input['client'] ?? null), 'notes' => $input['notes'] ?? null, 'is_active' => (bool) ($input['is_active'] ?? true)])->save();
        $base = ['company_id' => $article->company_id, 'article_id' => $article->id, 'created_at' => now(), 'updated_at' => now()];
        DB::table('article_waste_inputs')->where('article_id', $article->id)->delete();
        DB::table('article_waste_inputs')->insert(array_map(fn (array $line) => $base + ['waste_type_id' => $id(WasteType::class, $line['waste_type']),
            'kg_per_piece' => $line['kg_per_piece']], $input['inputs']));
        if (array_key_exists('materials', $input)) {
            DB::table('article_materials')->where('article_id', $article->id)->delete();
            DB::table('article_materials')->insert(array_map(fn (array $line) => $base + ['raw_material_id' => $id(RawMaterial::class, $line['material']),
                'quantity_per_piece' => $line['quantity_per_piece']], $input['materials']));
        }

        return $article;
    });

    Route::get('articles', function (Request $request, UpcyclingData $data) use ($view, $like, $page, $paged) {
        $view($request);
        // `ids[]`: only these (a picker shows the choice it already holds).
        $ids = array_filter((array) $request->input('ids', []), 'is_string');

        return $paged(Article::query()->where('kind', 'upcycled')
            ->when($ids, fn (Builder $query) => $query->whereIn('ulid', array_map('strtoupper', array_slice(array_values($ids), 0, 200))))
            ->when(! $request->boolean('with_inactive') && ! $ids, fn (Builder $query) => $query->where('is_active', true))
            ->when($request->string('search')->toString(), fn (Builder $query, string $value) => $query->where(fn (Builder $q) => $q->where('name', 'like', $like($value))->orWhere('reference', 'like', $like($value))))
            ->orderBy('reference')->paginate($page($request)), fn (Article $article) => $data->article($article));
    })->name('upcycling.articles.index');

    Route::post('articles', function (Request $request, UpcyclingData $data) use ($manage, $articleRules, $saveArticle) {
        $manage($request);

        return response()->json(['data' => $data->article($saveArticle(new Article, $request->validate($articleRules())))], 201);
    })->name('upcycling.articles.store');

    Route::get('articles/{article}', function (Request $request, Article $article, UpcyclingData $data) use ($view, $upcycled) {
        $view($request);
        $upcycled($article);

        return response()->json(['data' => $data->article($article)]);
    })->name('upcycling.articles.show');

    Route::put('articles/{article}', function (Request $request, Article $article, UpcyclingData $data) use ($manage, $upcycled, $articleRules, $saveArticle) {
        $manage($request);
        $upcycled($article);

        return response()->json(['data' => $data->article($saveArticle($article, $request->validate($articleRules($article))))]);
    })->name('upcycling.articles.update');

    /*
     * Upcycling orders.
     */
    $orderRules = fn (?ProductionOrder $of = null) => [
        'order_number' => ['required', 'string', 'max:60', Rule::unique('production_orders', 'order_number')->where('company_id', app(TenantContext::class)->companyId())->ignore($of?->id)],
        'article' => ['required', 'string', new TenantExists(Article::class, fn ($query) => $query->where('kind', 'upcycled'))],
        'customer_order' => ['nullable', 'string', new TenantExists(CustomerOrder::class)],
        'quantity_planned' => ['required', 'integer', 'between:1,100000000'],
        'status' => ['sometimes', Rule::in(['planned', 'in_progress', 'completed', 'cancelled'])],
        'started_on' => ['nullable', 'date'],
        'finished_on' => ['nullable', 'date', 'after_or_equal:started_on'],
        'notes' => ['nullable', 'string', 'max:1000'],
    ];
    $saveOrder = function (ProductionOrder $of, array $input) use ($id) {
        $articleId = $id(Article::class, $input['article']);
        $orderId = $id(CustomerOrder::class, $input['customer_order'] ?? null);
        // Made for a client order: the article is one of its lines.
        if ($orderId !== null && ! DB::table('customer_order_lines')->where('customer_order_id', $orderId)->where('article_id', $articleId)->exists()) {
            throw new BusinessRuleViolation('ARTICLE_NOT_IN_ORDER', 'This article is not on the chosen order.');
        }
        $of->fill(['order_number' => trim($input['order_number']), 'kind' => 'upcycling', 'article_id' => $articleId, 'customer_order_id' => $orderId,
            'quantity_planned' => (int) $input['quantity_planned'], 'status' => $input['status'] ?? ($of->status ?? 'planned'),
            'started_on' => $input['started_on'] ?? $of->started_on, 'finished_on' => $input['finished_on'] ?? null, 'notes' => $input['notes'] ?? null])->save();

        // Every column, as production's figures read them (a new order has only those it was given).
        return $of->refresh();
    };

    Route::get('orders', function (Request $request, UpcyclingData $data) use ($view, $like, $page, $paged) {
        $view($request);

        return $paged(ProductionOrder::query()->where('kind', 'upcycling')
            ->when($request->string('status')->toString(), fn (Builder $query, string $value) => $query->where('status', $value))
            ->when($request->string('search')->toString(), fn (Builder $query, string $value) => $query->where('order_number', 'like', $like($value)))
            ->when($request->string('article')->toString(), fn (Builder $query, string $value) => $query->whereIn('article_id', Article::query()->select('id')->where('ulid', strtoupper($value))))
            ->orderByDesc('id')->paginate($page($request)), fn (ProductionOrder $of) => $data->order($of));
    })->name('upcycling.orders.index');

    Route::post('orders', function (Request $request, UpcyclingData $data) use ($manage, $orderRules, $saveOrder) {
        $manage($request);

        return response()->json(['data' => $data->order($saveOrder(new ProductionOrder, $request->validate($orderRules())), detailed: true)], 201);
    })->name('upcycling.orders.store');

    Route::get('orders/{of}', function (Request $request, ProductionOrder $of, UpcyclingData $data) use ($view, $upcycling) {
        $view($request);
        $upcycling($of);

        return response()->json(['data' => $data->order($of, detailed: true)]);
    })->name('upcycling.orders.show');

    Route::put('orders/{of}', function (Request $request, ProductionOrder $of, UpcyclingData $data) use ($manage, $upcycling, $orderRules, $saveOrder) {
        $manage($request);
        $upcycling($of);

        return response()->json(['data' => $data->order($saveOrder($of, $request->validate($orderRules($of))), detailed: true)]);
    })->name('upcycling.orders.update');

    /*
     * The lots an order can use: on site, weighed, not hazardous, on the sites where the user may change lots; those
     * of the waste types its article takes first (all=1: every type).
     */
    Route::get('orders/{of}/available-lots', function (Request $request, ProductionOrder $of, AccessResolver $access) use ($view, $upcycling, $like, $page, $paged) {
        $view($request);
        $upcycling($of);
        $siteIds = $access->siteIdsFor($request->user(), 'lots.update');
        abort_if($siteIds === [], 403);
        $types = DB::table('article_waste_inputs')->where('article_id', $of->article_id)->pluck('waste_type_id');

        return $paged(WasteLot::query()->with(['site:id,ulid,name', 'zone:id,ulid,code,name', 'wasteType:id,ulid,code,name'])
            ->whereIn('status', [LotStatus::Created->value, LotStatus::Stored->value])->where('net_weight_kg', '>', 0)->where('is_hazardous', false)
            ->whereNotIn('id', DB::table('production_order_waste_lots')->select('waste_lot_id'))
            ->when($siteIds !== null, fn (Builder $query) => $query->whereIn('site_id', $siteIds))
            ->when(! $request->boolean('all') && $types->isNotEmpty(), fn (Builder $query) => $query->whereIn('waste_type_id', $types))
            ->when($request->string('search')->toString(), fn (Builder $query, string $value) => $query->where('lot_number', 'like', $like($value)))
            ->orderBy('generated_at')->orderBy('id')->paginate($page($request)),
            fn (WasteLot $lot) => ['ulid' => $lot->ulid, 'lot_number' => $lot->lot_number, 'net_weight_kg' => (string) $lot->net_weight_kg,
                'generated_at' => $lot->generated_at->toIso8601ZuluString(), 'status' => $lot->status->value,
                'site' => ['ulid' => $lot->site?->ulid, 'name' => $lot->site?->name], 'zone' => ['ulid' => $lot->zone?->ulid, 'code' => $lot->zone?->code, 'name' => $lot->zone?->name],
                'waste_type' => ['ulid' => $lot->wasteType?->ulid, 'code' => $lot->wasteType?->code, 'name' => $lot->wasteType?->name],
                'composition' => LotComposition::of($lot->id), 'matches_recipe' => $types->contains($lot->waste_type_id)]);
    })->name('upcycling.orders.available-lots');

    // The order uses these lots (a weight below a lot's: that part of it, split off).
    Route::post('orders/{of}/lots', function (Request $request, ProductionOrder $of, UseWasteLots $use, AccessResolver $access, UpcyclingData $data) use ($manage, $upcycling) {
        $manage($request);
        $upcycling($of);
        $siteIds = $access->siteIdsFor($request->user(), 'lots.update');
        abort_if($siteIds === [], 403);
        $input = $request->validate([
            'lots' => ['required', 'array', 'min:1', 'max:100'],
            'lots.*.lot' => ['required', 'string', 'ulid', 'distinct'],
            'lots.*.weight_kg' => ['nullable', 'decimal:0,3', 'gt:0'],
            'used_on' => ['nullable', 'date', 'before_or_equal:today'],
        ]);
        $use->handle($of, $input['lots'], $request->user(), $siteIds, $input['used_on'] ?? null);

        return response()->json(['data' => $data->order($of->refresh(), detailed: true)], 201);
    })->name('upcycling.orders.lots.store');

    // The module's figures over a period (default: this year).
    Route::get('stats', function (Request $request, UpcyclingData $data, AccessResolver $access) use ($view) {
        $view($request);
        $input = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        $siteIds = $access->siteIdsFor($request->user(), 'lots.view');
        abort_if($siteIds === [], 403);

        return ['data' => $data->stats(Carbon::parse($input['from'] ?? now()->startOfYear()->toDateString()), Carbon::parse($input['to'] ?? now()->toDateString()), $siteIds)];
    })->name('upcycling.stats');
});

// The catalogue of upcycled products and its public page.
require __DIR__.'/catalogue.php';
