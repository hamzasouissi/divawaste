<?php

use App\Modules\Common\Models\StoredFile;
use App\Modules\Common\Support\FileStorage;
use App\Modules\Identity\Support\LegalAcceptance;
use App\Modules\Production\Support\ImportEngine;
use App\Modules\Tenancy\Actions\RegisterCompany;
use App\Modules\Tenancy\Actions\ReviewCompany;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\Models\ExchangeRate;
use App\Modules\Tenancy\Requests\RegisterCompanyRequest;
use App\Modules\Tenancy\Resources\CompanyResource;
use App\Modules\Tenancy\Support\CompanyModules;
use App\Modules\Tenancy\Support\Onboarding;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/*
 * Public registration (M0-01, M0-03, M0-05, M0-10).
 */
Route::get('registration/options', function () {
    $json = fn ($rows) => $rows->map(fn ($row) => ['name' => json_decode((string) $row->name, true)] + (array) $row)->values();

    return response()->json(['data' => [
        'countries' => DB::table('countries')->where('is_signup_enabled', true)->where('is_active', true)->orderBy('iso2')
            ->get(['iso2', 'name', 'currency_code', 'phone_prefix', 'tax_id_label'])
            ->map(fn ($row) => ['name' => json_decode((string) $row->name, true), 'tax_id_label' => json_decode((string) $row->tax_id_label, true)] + (array) $row),
        'activities' => $json(DB::table('textile_activities')->where('is_active', true)->orderBy('sort_order')->get(['code', 'name'])),
        'plans' => DB::table('subscription_plans')->where('is_public', true)->where('is_active', true)->orderBy('sort_order')
            ->get(['code', 'name', 'billing_model', 'is_trial', 'trial_days'])
            ->map(fn ($row) => ['name' => json_decode((string) $row->name, true), 'is_trial' => (bool) $row->is_trial] + (array) $row),
        'accreditation_types' => DB::table('accreditation_types as t')->join('countries as c', 'c.id', '=', 't.country_id')
            ->where('t.is_active', true)->orderBy('t.id')->get(['c.iso2 as country', 't.code', 't.name', 't.covers_hazardous'])
            ->map(fn ($row) => ['name' => json_decode((string) $row->name, true), 'covers_hazardous' => (bool) $row->covers_hazardous] + (array) $row),
        'legal_documents' => LegalAcceptance::current(['terms', 'privacy', 'provider_terms'])
            ->map(fn ($doc) => ['type' => $doc->document_type, 'version' => $doc->version, 'title' => $doc->title, 'content_html' => $doc->content_html]),
    ]]);
})->name('registration.options');

Route::post('auth/register', fn (RegisterCompanyRequest $request, RegisterCompany $action) => (new CompanyResource(
    $action->handle($request->validated(), $request)
))->response()->setStatusCode(201))->name('auth.register')->middleware('throttle:5,1');

/*
 * Current company.
 */
Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    $current = fn () => Company::query()->findOrFail(app(TenantContext::class)->companyId());

    Route::get('company', fn () => new CompanyResource($current()))->name('company.show');

    /*
     * API keys: an ERP or a script of the company talks to DivaWaste directly (the owner, 2026-10-30: "maybe link to
     * their API"). A key acts with the rights of the person who made it, for this company only; it is shown once, and
     * lasts a year unless revoked. Only who may change the company makes or revokes them.
     */
    Route::get('company/api-keys', function (Request $request) use ($current) {
        abort_unless($request->user()->can('company.update'), 403);

        return ['data' => DB::table('personal_access_tokens as t')->join('users as u', 'u.id', '=', 't.tokenable_id')
            ->where('t.company_id', $current()->id)->where('t.name', 'like', 'api-key:%')->where(fn ($q) => $q->whereNull('t.expires_at')->orWhere('t.expires_at', '>', now()))
            ->orderByDesc('t.id')->get(['t.id', 't.name', 't.created_at', 't.last_used_at', 't.expires_at', 'u.first_name', 'u.last_name'])
            ->map(fn ($row) => ['id' => $row->id, 'name' => substr($row->name, 8), 'created_at' => $row->created_at, 'last_used_at' => $row->last_used_at,
                'expires_at' => $row->expires_at, 'owner' => trim("{$row->first_name} {$row->last_name}")])->all()];
    })->name('company.api-keys.index');

    Route::post('company/api-keys', function (Request $request) use ($current) {
        abort_unless($request->user()->can('company.update'), 403);
        $name = $request->validate(['name' => ['required', 'string', 'max:80']])['name'];
        $issued = $request->user()->createToken('api-key:'.trim($name), ['*'], now()->addYear());
        $issued->accessToken->forceFill(['company_id' => $current()->id])->save();

        return response()->json(['data' => ['id' => $issued->accessToken->id, 'name' => trim($name), 'token' => $issued->plainTextToken,
            'expires_at' => $issued->accessToken->expires_at?->toIso8601ZuluString()]], 201);
    })->name('company.api-keys.store')->middleware('throttle:action');

    Route::delete('company/api-keys/{id}', function (Request $request, int $id) use ($current) {
        abort_unless($request->user()->can('company.update'), 403);
        $deleted = DB::table('personal_access_tokens')->where('id', $id)->where('company_id', $current()->id)->where('name', 'like', 'api-key:%')->delete();
        abort_if($deleted === 0, 404);

        return response()->noContent();
    })->name('company.api-keys.destroy');

    Route::put('company', function (Request $request) use ($current) {
        abort_unless($request->user()->can('company.update'), 403);
        $input = $request->validate([
            'trade_name' => ['nullable', 'string', 'max:191'],
            'vat_number' => ['nullable', 'string', 'max:50'],
            'address_line1' => ['nullable', 'string', 'max:191'],
            'address_line2' => ['nullable', 'string', 'max:191'],
            'city' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'region' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:191'],
            'billing_email' => ['nullable', 'email', 'max:191'],
            'weight_variance_threshold_pct' => ['nullable', 'decimal:0,2', 'gt:0', 'lte:100'],
            // The placement efficiency a fabric of an article is cut with when the article does not say its own.
            'cutting_efficiency_pct' => ['nullable', 'decimal:0,2', 'gt:0', 'lte:100'],
        ]);

        // Legal name, tax ID and country identify the contracting party: they change through the platform only.
        $company = $current();
        $settings = array_filter(['weight_variance_threshold_pct' => $input['weight_variance_threshold_pct'] ?? null, 'cutting_efficiency_pct' => $input['cutting_efficiency_pct'] ?? null],
            fn ($value) => $value !== null);
        unset($input['weight_variance_threshold_pct'], $input['cutting_efficiency_pct']);
        $company->fill($input);
        if ($settings !== []) {
            $company->forceFill(['settings' => $settings + ($company->settings ?? [])]);
        }
        $company->save();

        return new CompanyResource($company);
    })->name('company.update');

    // M6-04: logo printed on exported reports.
    Route::post('company/logo', function (Request $request, FileStorage $files) use ($current) {
        abort_unless($request->user()->can('company.update'), 403);
        $request->validate(['file' => ['required', 'file', 'mimes:png,jpg,jpeg', 'mimetypes:image/png,image/jpeg', 'max:2048']]);

        $company = $current();
        $file = $files->store($request->file('file'), $company, 'logos', $request->user()->id, $company->id);
        $company->forceFill(['logo_stored_file_id' => $file->id])->save();

        return new CompanyResource($company);
    })->name('company.logo.store');

    Route::get('company/logo', function () use ($current) {
        $file = StoredFile::query()->where('company_id', $current()->id)->findOrFail($current()->logo_stored_file_id);

        return Storage::disk($file->disk)->response($file->path, null, ['Content-Type' => $file->mime_type, 'Cache-Control' => 'private, max-age=300']);
    })->name('company.logo.show');

    // The modules the company uses (they shape the interface only) and its answers to the first onboarding questions.
    Route::put('company/modules', function (Request $request) use ($current) {
        abort_unless($request->user()->can('company.update'), 403);
        $input = $request->validate([
            'modules' => ['nullable', 'array'],
            'modules.*' => ['boolean'],
            'profile' => ['nullable', 'array'],
            'profile.*' => ['boolean'],
            'industry' => ['nullable', Rule::in(CompanyModules::INDUSTRIES)],
        ]);
        $company = $current();
        if (isset($input['industry'])) {
            CompanyModules::setIndustry($company, $input['industry']);
        }
        if (isset($input['profile'])) {
            CompanyModules::answer($company, $input['profile']);
        }
        if (isset($input['modules'])) {
            CompanyModules::set($company, $input['modules']);
        }

        return new CompanyResource($company->refresh());
    })->name('company.modules.update');

    // PRD-05: the columns chosen for each kind of import file, by header name, found again on the next file.
    Route::get('company/import-mappings', function (Request $request) use ($current) {
        abort_unless(collect(array_keys(ImportEngine::TARGETS))->contains(fn (string $target) => ImportEngine::allowed($request->user(), $target)), 403);

        return response()->json(['data' => (object) ($current()->settings['import_mappings'] ?? [])]);
    })->name('company.import-mappings.index');

    Route::put('company/import-mappings/{target}', function (Request $request, string $target) use ($current) {
        abort_unless(preg_match('/^[a-z_]{2,40}$/', $target) === 1, 404);
        abort_unless(ImportEngine::allowed($request->user(), $target), 403);
        $mapping = $request->validate(['mapping' => ['present', 'array', 'max:60'], 'mapping.*' => ['string', 'max:191']])['mapping'];
        $company = $current();
        $saved = ($company->settings['import_mappings'] ?? []);
        $saved[$target] = $mapping;
        $company->forceFill(['settings' => ['import_mappings' => $saved] + ($company->settings ?? [])])->save();

        return response()->json(['data' => (object) $saved]);
    })->name('company.import-mappings.update');

    /*
     * Exchange rates: an amount in another currency (a purchase in dinars, a sale in euros) counts in the company's
     * currency at the rate of its date. Read by who sees production money, kept by who changes the company; an ERP sends
     * its own through the imports.
     */
    $rateRow = fn (ExchangeRate $rate) => ['ulid' => $rate->ulid, 'base_currency' => $rate->base_currency_code, 'quote_currency' => $rate->quote_currency_code,
        'rate' => rtrim(rtrim((string) $rate->rate, '0'), '.'), 'valid_from' => $rate->valid_from->toDateString(), 'source' => $rate->source, 'updated_at' => $rate->updated_at?->toIso8601ZuluString()];
    $rateInput = fn (Request $request, ?ExchangeRate $rate = null) => $request->validate([
        'base_currency' => ['required', 'string', 'size:3', 'exists:currencies,code', 'different:quote_currency'],
        'quote_currency' => ['required', 'string', 'size:3', 'exists:currencies,code'],
        'rate' => ['required', 'decimal:0,8', 'gt:0', 'lt:10000000000'],
        'valid_from' => ['required', 'date',
            Rule::unique('exchange_rates', 'valid_from')->where('company_id', app(TenantContext::class)->companyId())
                ->where('base_currency_code', (string) $request->input('base_currency'))->where('quote_currency_code', (string) $request->input('quote_currency'))->ignore($rate?->id)],
    ]);
    $rateValues = fn (array $input) => ['base_currency_code' => $input['base_currency'], 'quote_currency_code' => $input['quote_currency'], 'rate' => $input['rate'],
        'valid_from' => $input['valid_from'], 'source' => 'manual'];

    Route::get('company/exchange-rates', function (Request $request) use ($current, $rateRow) {
        abort_unless($request->user()->can('company.update') || $request->user()->can('production.finance.view'), 403);

        return response()->json([
            'data' => ExchangeRate::query()->orderBy('base_currency_code')->orderBy('quote_currency_code')->orderByDesc('valid_from')->get()->map($rateRow)->values(),
            'meta' => ['currency' => $current()->currency_code, 'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('code')->pluck('code')],
        ]);
    })->name('company.exchange-rates.index');

    Route::post('company/exchange-rates', function (Request $request) use ($rateRow, $rateInput, $rateValues) {
        abort_unless($request->user()->can('company.update'), 403);

        return response()->json(['data' => $rateRow(ExchangeRate::query()->create($rateValues($rateInput($request))))], 201);
    })->name('company.exchange-rates.store');

    Route::put('company/exchange-rates/{rate}', function (Request $request, ExchangeRate $rate) use ($rateRow, $rateInput, $rateValues) {
        abort_unless($request->user()->can('company.update'), 403);
        $rate->update($rateValues($rateInput($request, $rate)));

        return response()->json(['data' => $rateRow($rate)]);
    })->name('company.exchange-rates.update');

    Route::delete('company/exchange-rates/{rate}', function (Request $request, ExchangeRate $rate) {
        abort_unless($request->user()->can('company.update'), 403);
        $rate->delete();

        return response()->noContent();
    })->name('company.exchange-rates.destroy');

    // M0-07.
    Route::get('onboarding', fn () => response()->json(['data' => Onboarding::state($current())]))->name('onboarding.show');

    Route::put('onboarding/steps/{step}', function (Request $request, string $step) use ($current) {
        abort_unless($request->user()->can('company.update'), 403);
        abort_unless(in_array($step, Onboarding::STEPS, true), 404);
        $company = $current();
        Onboarding::skip($company, $step, (bool) $request->validate(['skipped' => ['required', 'boolean']])['skipped']);

        return response()->json(['data' => Onboarding::state($company)]);
    })->name('onboarding.steps.update');

    Route::post('onboarding/dismiss', function (Request $request) use ($current) {
        abort_unless($request->user()->can('company.update'), 403);
        $company = $current();
        Onboarding::dismiss($company);

        return response()->json(['data' => Onboarding::state($company)]);
    })->name('onboarding.dismiss');
});

/*
 * Platform back-office (M0-06). No tenant context: guarded by platform permissions held by Diva Software staff.
 */
Route::middleware('auth:sanctum')->prefix('platform')->group(function () {
    $allow = fn (Request $request, string $permission) => abort_unless($request->user()->hasPermissionTo($permission), 403);

    Route::get('companies', function (Request $request) use ($allow) {
        $allow($request, 'platform.companies.review');
        $filter = $request->validate([
            'filter.status' => ['nullable', Rule::in(['pending_verification', 'pending_approval', 'active', 'rejected', 'suspended', 'closed'])],
            'filter.type' => ['nullable', Rule::in(['industrial', 'provider'])],
            'filter.search' => ['nullable', 'string', 'max:100'],
            'filter.plan_requested' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ])['filter'] ?? [];

        return CompanyResource::collection(Company::query()
            // Clients waiting for the platform to activate the paid plan they asked for.
            ->when(filter_var($filter['plan_requested'] ?? false, FILTER_VALIDATE_BOOLEAN), fn ($query) => $query->where('status', 'active')->where('company_type', 'industrial')
                ->whereNotNull('settings->requested_plan')->where('settings->requested_plan', '!=', 'trial'))
            ->when($filter['status'] ?? null, fn ($query, $value) => $query->where('status', $value))
            ->when($filter['type'] ?? null, fn ($query, $value) => $query->where('company_type', $value))
            ->when($filter['search'] ?? null, fn ($query, $value) => $query->where(fn ($q) => $q
                ->where('legal_name', 'like', '%'.addcslashes($value, '%_\\').'%')->orWhere('tax_id', 'like', addcslashes($value, '%_\\').'%')))
            ->orderByRaw("status = 'pending_approval' desc")->orderByDesc('submitted_at')->orderByDesc('id')
            ->paginate(min((int) $request->integer('per_page', 25), 100)));
    })->name('platform.companies.index');

    Route::get('companies/{company}', function (Request $request, Company $company, TenantContext $context) use ($allow) {
        $allow($request, 'platform.companies.review');
        $contact = DB::table('users')->where('id', $company->primary_contact_user_id)->first(['first_name', 'last_name', 'email', 'phone', 'email_verified_at']);

        return response()->json(['data' => (new CompanyResource($company))->resolve($request) + [
            'rejection_reason' => $company->rejection_reason,
            'country_name' => json_decode((string) DB::table('countries')->where('id', $company->country_id)->value('name'), true),
            'activity_names' => DB::table('company_textile_activities as cta')->join('textile_activities as a', 'a.id', '=', 'cta.textile_activity_id')
                ->where('cta.company_id', $company->id)->orderBy('a.sort_order')->pluck('a.name')->map(fn ($name) => json_decode((string) $name, true)),
            // What the operator of the platform needs to run the account: where it works, who uses it, what it owes,
            // what was decided about it. Never its lots, pickups or documents.
            'sites' => DB::table('sites')->where('company_id', $company->id)->whereNull('deleted_at')->orderBy('name')->get(['code', 'name', 'city', 'is_active'])
                ->map(fn ($site) => ['code' => $site->code, 'name' => $site->name, 'city' => $site->city, 'is_active' => (bool) $site->is_active]),
            'users' => DB::table('company_users as cu')->join('users as u', 'u.id', '=', 'cu.user_id')->where('cu.company_id', $company->id)->whereNull('cu.removed_at')
                ->orderBy('u.last_name')->limit(50)->get(['u.id', 'u.first_name', 'u.last_name', 'u.email', 'cu.status', 'u.last_login_at'])
                ->map(fn ($user) => ['name' => trim("{$user->first_name} {$user->last_name}"), 'email' => $user->email, 'status' => $user->status,
                    'last_login_at' => $user->last_login_at === null ? null : now()->parse($user->last_login_at)->toIso8601ZuluString(),
                    'roles' => DB::table('user_role_assignments as ra')->join('roles as r', 'r.id', '=', 'ra.role_id')->where('ra.company_id', $company->id)
                        ->where('ra.user_id', $user->id)->distinct()->get(['r.name', 'r.label'])
                        ->map(fn ($role) => json_decode((string) $role->label, true)['fr'] ?? $role->name)->values()]),
            'invoices' => DB::table('invoices')->where('company_id', $company->id)->where('status', '!=', 'draft')->orderByDesc('issue_date')->orderByDesc('id')->limit(12)
                ->get(['ulid', 'invoice_number', 'status', 'issue_date', 'due_date', 'currency_code', 'total_amount', 'amount_paid']),
            'activity' => DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_user_id')->where('a.company_id', $company->id)
                ->whereIn('a.auditable_type', ['companies', 'provider_accreditations', 'company_subscriptions', 'invoices', 'payments'])->whereNotIn('a.event', ['created', 'updated'])
                ->orderByDesc('a.created_at')->orderByDesc('a.id')->limit(10)->get(['a.event', 'a.created_at', 'a.new_values', 'u.first_name', 'u.last_name'])
                ->map(fn ($row) => ['event' => $row->event, 'occurred_at' => now()->parse($row->created_at)->toIso8601ZuluString(),
                    'actor' => trim("{$row->first_name} {$row->last_name}") ?: null, 'reason' => json_decode((string) $row->new_values, true)['reason'] ?? null]),
            'suspension_reason' => $company->suspension_reason,
            'requested_plan' => $company->settings['requested_plan'] ?? null,
            'requested_sites' => $company->settings['requested_sites'] ?? null,
            'subscription' => ($subscription = DB::table('company_subscriptions as s')->join('subscription_plans as p', 'p.id', '=', 's.subscription_plan_id')
                ->where('s.company_id', $company->id)->where('s.is_current', true)
                ->first(['p.code', 'p.name', 's.status', 's.billing_interval', 's.sites_quantity', 's.currency_code', 's.price_snapshot', 's.trial_ends_at', 's.current_period_end', 's.cancel_at_period_end'])) === null ? null : [
                    'plan' => $subscription->code, 'name' => json_decode((string) $subscription->name, true), 'status' => $subscription->status,
                    'billing_interval' => $subscription->billing_interval, 'sites_quantity' => $subscription->sites_quantity, 'currency_code' => $subscription->currency_code,
                    'unit_amount' => json_decode((string) $subscription->price_snapshot, true)['unit_amount'] ?? null,
                    'trial_ends_at' => $subscription->trial_ends_at, 'current_period_end' => $subscription->current_period_end, 'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
                ],
            'contact' => $contact === null ? null : [
                'name' => trim("{$contact->first_name} {$contact->last_name}"), 'email' => $contact->email, 'phone' => $contact->phone,
                'email_verified' => $contact->email_verified_at !== null,
            ],
            'counts' => [
                'sites' => DB::table('sites')->where('company_id', $company->id)->whereNull('deleted_at')->count(),
                'users' => DB::table('company_users')->where('company_id', $company->id)->where('status', 'active')->count(),
                'lots' => DB::table('waste_lots')->where('company_id', $company->id)->count(),
            ],
            'accreditations' => DB::table('provider_accreditations as a')->join('accreditation_types as t', 't.id', '=', 'a.accreditation_type_id')
                ->where('a.company_id', $company->id)->whereNull('a.deleted_at')->orderBy('a.expires_on')
                ->get(['a.ulid', 't.code as type', 't.name', 'a.reference_number', 'a.valid_from', 'a.expires_on', 'a.review_status', 'a.rejection_reason'])
                ->map(fn ($row) => ['name' => json_decode((string) $row->name, true)] + (array) $row),
        ]]);
    })->name('platform.companies.show');

    Route::post('companies/{company}/approve', function (Request $request, Company $company, ReviewCompany $review) use ($allow) {
        $allow($request, 'platform.companies.review');

        return new CompanyResource($review->approve($company, $request->user()));
    })->name('platform.companies.approve');

    Route::post('companies/{company}/reject', function (Request $request, Company $company, ReviewCompany $review) use ($allow) {
        $allow($request, 'platform.companies.review');

        return new CompanyResource($review->reject($company, (string) $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'], $request->user()));
    })->name('platform.companies.reject');

    Route::post('companies/{company}/suspend', function (Request $request, Company $company, ReviewCompany $review) use ($allow) {
        $allow($request, 'platform.companies.suspend');

        return new CompanyResource($review->suspend($company, (string) $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'], $request->user()));
    })->name('platform.companies.suspend');

    Route::post('companies/{company}/reactivate', function (Request $request, Company $company, ReviewCompany $review) use ($allow) {
        $allow($request, 'platform.companies.suspend');

        return new CompanyResource($review->reactivate($company, $request->user()));
    })->name('platform.companies.reactivate');
});
