<?php

use App\Modules\Common\Exceptions\BusinessRuleViolation;
use App\Modules\Common\Models\StoredFile;
use App\Modules\Common\Support\FileStorage;
use App\Modules\Notifications\Actions\NotifyUsers;
use App\Modules\Production\Models\Article;
use App\Modules\Production\Models\CustomerOrder;
use App\Modules\Production\Models\ProductionClient;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\Rules\TenantExists;
use App\Modules\Tenancy\Support\CompanyModules;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Upcycling\Models\CatalogueProduct;
use App\Modules\Upcycling\Models\CatalogueRequest;
use App\Modules\Upcycling\Models\UpcyclingCatalogue;
use App\Modules\Upcycling\Support\CatalogueData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/*
 * The catalogue of upcycled products (module "upcycling"). The company writes a sheet per upcycled article (text,
 * price, photos) and publishes those it wants; its catalogue has a secret link that answers without an account once
 * it is made public. Buyers send requests from it; the company answers them, declines them, or makes them a client
 * order of production. Same rights as production.
 */
$photo = fn (StoredFile $file, string $cache) => Storage::disk($file->disk)->response($file->path, null,
    ['Content-Type' => $file->mime_type, 'Cache-Control' => $cache, 'X-Content-Type-Options' => 'nosniff']);

Route::middleware(['auth:sanctum', 'tenant'])->prefix('upcycling/catalogue')->group(function () use ($photo) {
    $view = fn (Request $request) => abort_unless($request->user()->can('production.view'), 403);
    $manage = fn (Request $request) => abort_unless($request->user()->can('production.manage'), 403);
    $upcycled = fn (Article $article) => abort_unless($article->kind === 'upcycled', 404);
    $sheet = fn (Article $article) => CatalogueProduct::query()->firstOrCreate(['article_id' => $article->id], ['is_published' => false]);

    // The catalogue and every upcycled article in use, with its sheet when it has one.
    Route::get('', function (Request $request, CatalogueData $data) use ($view) {
        $view($request);

        return response()->json(['data' => $data->catalogue(UpcyclingCatalogue::current()) + [
            'products' => Article::query()->where('kind', 'upcycled')->where('is_active', true)->orderBy('reference')->get()
                ->map(fn (Article $article) => $data->product($article))->values(),
        ]]);
    })->name('upcycling.catalogue.show');

    Route::put('', function (Request $request, CatalogueData $data) use ($manage) {
        $manage($request);
        $catalogue = UpcyclingCatalogue::current();
        $catalogue->update($request->validate([
            'is_public' => ['required', 'boolean'],
            'title' => ['nullable', 'string', 'max:191'],
            'intro' => ['nullable', 'string', 'max:2000'],
            'contact_email' => ['nullable', 'email', 'max:191'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
        ]));

        return response()->json(['data' => $data->catalogue($catalogue)]);
    })->name('upcycling.catalogue.update');

    // A new secret: the link given so far stops working.
    Route::post('link', function (Request $request, CatalogueData $data) use ($manage) {
        $manage($request);
        $catalogue = UpcyclingCatalogue::current();
        $catalogue->update(['token' => UpcyclingCatalogue::newToken()]);

        return response()->json(['data' => $data->catalogue($catalogue)]);
    })->name('upcycling.catalogue.link');

    Route::put('products/{article}', function (Request $request, Article $article, CatalogueData $data) use ($manage, $upcycled, $sheet) {
        $manage($request);
        $upcycled($article);
        $input = $request->validate([
            'is_published' => ['required', 'boolean'],
            'title' => ['nullable', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:4000'],
            'price' => ['nullable', 'decimal:0,3', 'gte:0', 'lte:999999999'],
            'currency_code' => ['nullable', 'required_with:price', 'string', 'size:3', 'exists:currencies,code'],
            'min_quantity' => ['nullable', 'integer', 'between:1,100000000'],
            'lead_time_days' => ['nullable', 'integer', 'between:0,365'],
        ]);
        $product = $sheet($article);
        $product->update($input + ['title' => null, 'description' => null, 'price' => null, 'currency_code' => null, 'min_quantity' => null, 'lead_time_days' => null]);

        return response()->json(['data' => $data->product($article, $product)]);
    })->name('upcycling.catalogue.products.update');

    Route::post('products/{article}/photos', function (Request $request, Article $article, CatalogueData $data, FileStorage $files, TenantContext $context) use ($manage, $upcycled, $sheet) {
        $manage($request);
        $upcycled($article);
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp', 'max:5120']]);
        $product = $sheet($article);
        $count = DB::table('catalogue_product_photos')->where('catalogue_product_id', $product->id)->count();
        if ($count >= 6) {
            throw new BusinessRuleViolation('CATALOGUE_PHOTOS_FULL', 'A product has at most 6 photos.');
        }
        $company = Company::query()->findOrFail($context->companyId());
        $file = $files->store($request->file('file'), $company, 'catalogue_photos', $request->user()->id, $company->id);
        DB::table('catalogue_product_photos')->insert(['company_id' => $company->id, 'catalogue_product_id' => $product->id, 'stored_file_id' => $file->id,
            'position' => $count, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => $data->product($article, $product)], 201);
    })->name('upcycling.catalogue.photos.store');

    Route::delete('products/{article}/photos/{file}', function (Request $request, Article $article, string $file, CatalogueData $data) use ($manage, $upcycled) {
        $manage($request);
        $upcycled($article);
        $product = CatalogueProduct::query()->where('article_id', $article->id)->firstOrFail();
        $stored = StoredFile::query()->where('company_id', $product->getAttribute('company_id'))->where('ulid', strtoupper($file))->firstOrFail();
        abort_unless(DB::table('catalogue_product_photos')->where('catalogue_product_id', $product->id)->where('stored_file_id', $stored->id)->delete() > 0, 404);
        $stored->forceFill(['deleted_by_user_id' => $request->user()->id, 'deletion_reason' => 'catalogue photo removed'])->save();
        $stored->delete();

        return response()->json(['data' => $data->product($article, $product)]);
    })->name('upcycling.catalogue.photos.destroy');

    Route::get('photos/{file}', function (Request $request, string $file, TenantContext $context) use ($view, $photo) {
        $view($request);
        $stored = StoredFile::query()->where('company_id', $context->companyId())->where('purpose', 'catalogue_photos')->where('ulid', strtoupper($file))->firstOrFail();

        return $photo($stored, 'private, max-age=300');
    })->name('upcycling.catalogue.photos.show');

    /*
     * Requests of buyers.
     */
    Route::get('requests', function (Request $request, CatalogueData $data) use ($view) {
        $view($request);
        $ids = array_filter((array) $request->input('ids', []), 'is_string');
        $paginator = CatalogueRequest::query()
            // `ids[]`: these requests (the one a notification opens).
            ->when($ids, fn (Builder $query) => $query->whereIn('ulid', array_map('strtoupper', array_slice(array_values($ids), 0, 100))))
            ->when($request->string('status')->toString(), fn (Builder $query, string $value) => $query->where('status', $value))
            ->orderByRaw("status = 'new' desc")->orderByDesc('id')->paginate(min((int) $request->integer('per_page', 25), 200));

        return response()->json(['data' => collect($paginator->items())->map(fn (CatalogueRequest $item) => $data->request($item))->values(),
            'meta' => ['current_page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total(), 'last_page' => $paginator->lastPage()]]);
    })->name('upcycling.catalogue.requests.index');

    Route::put('requests/{catalogueRequest}', function (Request $request, CatalogueRequest $catalogueRequest, CatalogueData $data) use ($manage) {
        $manage($request);
        $input = $request->validate([
            'status' => ['required', Rule::in(['new', 'answered', 'declined'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($catalogueRequest->status === 'converted') {
            throw new BusinessRuleViolation('CATALOGUE_REQUEST_CONVERTED', 'This request is already a client order.');
        }
        $catalogueRequest->update($input + ['handled_by_user_id' => $request->user()->id, 'handled_at' => now()]);

        return response()->json(['data' => $data->request($catalogueRequest)]);
    })->name('upcycling.catalogue.requests.update');

    // The request becomes a client order of production, for an existing client or one made from the buyer.
    Route::post('requests/{catalogueRequest}/order', function (Request $request, CatalogueRequest $catalogueRequest, CatalogueData $data, TenantContext $context) use ($manage) {
        $manage($request);
        if ($catalogueRequest->status === 'converted') {
            throw new BusinessRuleViolation('CATALOGUE_REQUEST_CONVERTED', 'This request is already a client order.');
        }
        $companyId = $context->companyId();
        $input = $request->validate([
            'client' => ['nullable', 'required_without:new_client', 'string', new TenantExists(ProductionClient::class)],
            'new_client' => ['nullable', 'required_without:client', 'array'],
            'new_client.code' => ['required_with:new_client', 'string', 'max:40', Rule::unique('production_clients', 'code')->where('company_id', $companyId)],
            'new_client.name' => ['required_with:new_client', 'string', 'max:191'],
            'article' => ['nullable', 'string', new TenantExists(Article::class, fn ($query) => $query->where('kind', 'upcycled'))],
            'order_number' => ['required', 'string', 'max:60', Rule::unique('customer_orders', 'order_number')->where('company_id', $companyId)],
            'quantity' => ['required', 'integer', 'between:1,100000000'],
            'unit_price' => ['nullable', 'decimal:0,4', 'gte:0'],
            'currency_code' => ['nullable', 'string', 'size:3', 'exists:currencies,code'],
            'due_on' => ['nullable', 'date'],
        ]);
        $articleId = isset($input['article']) ? (int) Article::query()->where('ulid', strtoupper($input['article']))->value('id') : $catalogueRequest->article_id;
        if ($articleId === null) {
            throw new BusinessRuleViolation('CATALOGUE_REQUEST_NO_ARTICLE', 'Choose the article the order is for.');
        }
        // Prices only from who may see them.
        $money = (bool) $request->user()->can('production.finance.view');

        DB::transaction(function () use ($catalogueRequest, $input, $articleId, $money, $request) {
            $client = isset($input['client']) ? ProductionClient::query()->where('ulid', strtoupper($input['client']))->firstOrFail()
                : ProductionClient::query()->create(['code' => trim($input['new_client']['code']), 'name' => trim($input['new_client']['name']),
                    'contact_name' => $catalogueRequest->getAttribute('buyer_name'), 'email' => $catalogueRequest->getAttribute('email'),
                    'phone' => $catalogueRequest->getAttribute('phone'), 'country_code' => $catalogueRequest->getAttribute('country_code'), 'is_active' => true]);
            $order = CustomerOrder::query()->create(['order_number' => trim($input['order_number']), 'production_client_id' => $client->id,
                'ordered_on' => now()->toDateString(), 'due_on' => $input['due_on'] ?? null, 'status' => 'open',
                'currency_code' => $money ? ($input['currency_code'] ?? null) : null,
                'notes' => Str::limit(__('upcycling.catalogue_order_note', ['date' => $catalogueRequest->getAttribute('created_at')->toDateString()])
                    .($catalogueRequest->getAttribute('message') ? ' — '.$catalogueRequest->getAttribute('message') : ''), 1000)]);
            DB::table('customer_order_lines')->insert(['company_id' => $order->getAttribute('company_id'), 'customer_order_id' => $order->id, 'article_id' => $articleId,
                'quantity' => (int) $input['quantity'], 'unit_price' => $money ? ($input['unit_price'] ?? null) : null, 'created_at' => now(), 'updated_at' => now()]);
            $catalogueRequest->update(['status' => 'converted', 'customer_order_id' => $order->id, 'article_id' => $articleId,
                'handled_by_user_id' => $request->user()->id, 'handled_at' => now()]);
        });

        return response()->json(['data' => $data->request($catalogueRequest->refresh())], 201);
    })->name('upcycling.catalogue.requests.order');
});

/*
 * The public catalogue: no account, its secret link only, and only while the company keeps it public, is active and
 * uses the module. Everything is read as that company.
 */
Route::prefix('public/catalogue/{token}')->where(['token' => '[a-z0-9]{40}'])->group(function () use ($photo) {
    $open = function (string $token): array {
        $catalogue = UpcyclingCatalogue::withoutGlobalScopes()->where('token', $token)->where('is_public', true)->first();
        $company = $catalogue === null ? null : Company::query()->where('id', $catalogue->company_id)->where('status', 'active')->first();
        abort_if($company === null || ! CompanyModules::of($company)['upcycling'], 404);

        return [$catalogue, $company];
    };
    $locale = fn (Request $request) => in_array($request->query('lang'), ['fr', 'en'], true) ? $request->query('lang') : 'fr';

    Route::get('', function (Request $request, string $token, CatalogueData $data, TenantContext $context) use ($open, $locale) {
        [$catalogue, $company] = $open($token);

        return response()->json(['data' => $context->runAs($company, fn () => $data->public($catalogue, $company, $locale($request)))]);
    })->name('public.catalogue.show')->middleware('throttle:60,1');

    Route::get('photos/{file}', function (string $token, string $file, TenantContext $context) use ($open, $photo) {
        [, $company] = $open($token);
        // A photo of a published product of this company, nothing else.
        $stored = $context->runAs($company, fn () => StoredFile::query()->where('company_id', $company->id)->where('ulid', strtoupper($file))
            ->whereIn('id', DB::table('catalogue_product_photos as p')->join('catalogue_products as c', 'c.id', '=', 'p.catalogue_product_id')
                ->where('c.company_id', $company->id)->where('c.is_published', true)->select('p.stored_file_id'))->firstOrFail());

        return $photo($stored, 'public, max-age=3600');
    })->name('public.catalogue.photos')->middleware('throttle:240,1');

    Route::get('logo', function (string $token) use ($open, $photo) {
        [, $company] = $open($token);

        return $photo(StoredFile::query()->where('company_id', $company->id)->findOrFail($company->getAttribute('logo_stored_file_id')), 'public, max-age=3600');
    })->name('public.catalogue.logo')->middleware('throttle:60,1');

    // A buyer's request: the company is told; nothing is sent to the address given.
    Route::post('requests', function (Request $request, string $token, TenantContext $context, NotifyUsers $notify) use ($open) {
        [, $company] = $open($token);
        $input = $request->validate([
            'product' => ['nullable', 'string', 'ulid'],
            'name' => ['required', 'string', 'max:191'],
            'company' => ['nullable', 'string', 'max:191'],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:30'],
            'country_code' => ['nullable', 'string', 'size:2', 'alpha'],
            'quantity' => ['nullable', 'integer', 'between:1,100000000'],
            'message' => ['nullable', 'string', 'max:4000'],
            'lang' => ['nullable', Rule::in(['fr', 'en'])],
            // Left empty by people; robots fill it.
            'website' => ['nullable', 'string', 'max:191'],
        ]);
        if (filled($input['website'] ?? null)) {
            return response()->json(['data' => ['received' => true]], 201);
        }

        $context->runAs($company, function () use ($input, $notify, $company) {
            $article = null;
            if (isset($input['product'])) {
                $article = Article::query()->where('ulid', strtoupper($input['product']))->where('kind', 'upcycled')
                    ->whereIn('id', CatalogueProduct::query()->select('article_id')->where('is_published', true))->first();
                abort_if($article === null, 422, 'Unknown product.');
            }
            $item = CatalogueRequest::query()->create(['article_id' => $article?->id, 'buyer_name' => trim($input['name']), 'buyer_company' => $input['company'] ?? null,
                'email' => trim($input['email']), 'phone' => $input['phone'] ?? null, 'country_code' => isset($input['country_code']) ? strtoupper($input['country_code']) : null,
                'quantity' => $input['quantity'] ?? null, 'message' => $input['message'] ?? null, 'status' => 'new', 'locale' => $input['lang'] ?? null]);
            $title = $article === null ? null : (CatalogueProduct::query()->where('article_id', $article->id)->value('title') ?: $article->name);
            $notify->toCompanyPermission($company->id, 'production.view', 'upcycling.catalogue_request',
                ['buyer' => trim(($input['company'] ?? '') !== '' ? $input['name'].' ('.$input['company'].')' : $input['name']), 'product' => $title ?? '—'],
                '/upcycling/requests?request='.$item->ulid);
        });

        return response()->json(['data' => ['received' => true]], 201);
    })->name('public.catalogue.requests')->middleware('throttle:5,1');
});
