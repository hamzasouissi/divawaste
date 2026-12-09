<?php

use App\Modules\Common\Exceptions\BusinessRuleViolation;
use App\Modules\Common\Support\DocumentLanguage;
use App\Modules\Documents\Support\AuthorizationQuota;
use App\Modules\Identity\Authorization\AccessResolver;
use App\Modules\Pickups\Enums\PickupStatus;
use App\Modules\Pickups\Models\Pickup;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\RawMaterial;
use App\Modules\Production\Support\LotOrigin;
use App\Modules\Sites\Actions\EvaluateStockThresholds;
use App\Modules\Sites\Models\Zone;
use App\Modules\Sites\Support\StockQuery;
use App\Modules\Tenancy\Rules\TenantExists;
use App\Modules\Tenancy\Support\ExchangeRates;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Waste\Actions\CreateWasteLot;
use App\Modules\Waste\Actions\LotComposition;
use App\Modules\Waste\Actions\TransformLots;
use App\Modules\Waste\Actions\TransitionLot;
use App\Modules\Waste\DTOs\GroupWasteLotsData;
use App\Modules\Waste\DTOs\SplitWasteLotData;
use App\Modules\Waste\Enums\LotStatus;
use App\Modules\Waste\Enums\ScrapCategory;
use App\Modules\Waste\Models\ScrapReason;
use App\Modules\Waste\Models\WasteLot;
use App\Modules\Waste\Models\WasteLotEvent;
use App\Modules\Waste\Requests\StoreWasteLotRequest;
use App\Modules\Waste\Resources\WasteLotResource;
use App\Modules\Waste\Rules\ValidComposition;
use App\Modules\Waste\Support\LotLabel;
use App\Modules\Waste\Support\ScrapReasons;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    /*
     * Lot register: search, filters, sort, pagination (server side — the table holds millions of rows).
     */
    Route::get('lots', function (Request $request, AccessResolver $access) {
        $siteIds = $access->siteIdsFor($request->user(), 'lots.view');
        abort_if($siteIds === [], 403);
        $input = $request->validate([
            'filter.status' => ['nullable', 'array'],
            'filter.status.*' => [Rule::enum(LotStatus::class)],
            'filter.site' => ['nullable', 'string', 'ulid'],
            'filter.zone' => ['nullable', 'string', 'ulid'],
            'filter.waste_type' => ['nullable', 'string', 'ulid'],
            'filter.hazardous' => ['nullable', 'boolean'],
            'filter.on_site' => ['nullable', 'boolean'],
            'filter.from' => ['nullable', 'date'],
            'filter.to' => ['nullable', 'date', 'after_or_equal:filter.from'],
            'filter.search' => ['nullable', 'string', 'max:64'],
            'filter.production_order' => ['nullable', 'string', 'ulid'],
            'filter.raw_material' => ['nullable', 'string', 'ulid'],
            // Lots still waiting for their weight.
            'filter.unweighed' => ['nullable', 'boolean'],
            'filter.scrap_reason' => ['nullable', 'string', 'ulid'],
            'sort' => ['nullable', Rule::in(['generated_at', '-generated_at', 'net_weight_kg', '-net_weight_kg', 'lot_number', '-lot_number'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $filter = $input['filter'] ?? [];
        $sort = $input['sort'] ?? '-generated_at';

        return WasteLotResource::collection(WasteLot::query()->with(WasteLotResource::RELATIONS)
            ->when($siteIds !== null, fn ($query) => $query->whereIn('site_id', $siteIds))
            ->when($filter['status'] ?? null, fn ($query, $value) => $query->whereIn('status', $value))
            ->when($filter['on_site'] ?? false, fn ($query) => $query->whereIn('status', [LotStatus::Created, LotStatus::Stored, LotStatus::AwaitingPickup]))
            ->when($filter['site'] ?? null, fn ($query, $value) => $query->whereRelation('site', 'ulid', strtoupper($value)))
            ->when($filter['zone'] ?? null, fn ($query, $value) => $query->whereRelation('zone', 'ulid', strtoupper($value)))
            ->when($filter['waste_type'] ?? null, fn ($query, $value) => $query->whereRelation('wasteType', 'ulid', strtoupper($value)))
            ->when(isset($filter['hazardous']), fn ($query) => $query->where('is_hazardous', (bool) $filter['hazardous']))
            ->when($filter['from'] ?? null, fn ($query, $value) => $query->where('generated_at', '>=', $value))
            ->when($filter['to'] ?? null, fn ($query, $value) => $query->where('generated_at', '<', now()->parse($value)->addDay()->startOfDay()))
            ->when($filter['production_order'] ?? null, fn ($query, $value) => $query->whereIn('production_order_id', ProductionOrder::query()->select('id')->where('ulid', strtoupper($value))))
            ->when($filter['unweighed'] ?? false, fn ($query) => $query->whereNull('net_weight_kg'))
            ->when($filter['scrap_reason'] ?? null, fn ($query, $value) => $query->whereIn('scrap_reason_id', ScrapReason::query()->select('id')->where('ulid', strtoupper($value))))
            ->when($filter['raw_material'] ?? null, fn ($query, $value) => $query->whereIn('raw_material_id', RawMaterial::query()->select('id')->where('ulid', strtoupper($value))))
            // Lot numbers are searched by prefix so the (company_id, lot_number) index is used.
            ->when($filter['search'] ?? null, fn ($query, $value) => $query->where('lot_number', 'like', addcslashes(strtoupper($value), '%_\\').'%'))
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderByDesc('id')
            ->paginate(min((int) $request->integer('per_page', 25), 100)));
    })->name('lots.index');

    Route::post('lots', function (StoreWasteLotRequest $request, CreateWasteLot $action, EvaluateStockThresholds $thresholds) {
        $lot = $action->handle($request->toData(), $request->user());
        $thresholds->forSite($lot->site_id);

        return (new WasteLotResource($lot))->response()->setStatusCode(201);
    })->name('lots.store');

    /*
     * M2-02: what a scanned QR (or, later, RFID) tag designates. Tags of another company are simply unknown.
     * The lot number printed on the label is accepted too: it is what an operator types when the camera cannot read.
     */
    Route::get('lots/scan/{tag}', function (Request $request, string $tag) {
        abort_if(strlen($tag) > 64, 404);
        $lot = WasteLot::query()->whereHas('tags', fn ($query) => $query->where('tag_value', $tag)->where('is_active_flag', true))->first()
            ?? WasteLot::query()->where('lot_number', strtoupper(trim($tag)))->firstOrFail();
        abort_unless($request->user()->can('lots.view', $lot->site_id), 403);

        return new WasteLotResource($lot);
    })->name('lots.scan');

    Route::get('lots/{lot}', function (Request $request, WasteLot $lot) {
        abort_unless($request->user()->can('lots.view', $lot->site_id), 403);

        $materials = DB::table('waste_lot_compositions as c')->join('materials as m', 'm.id', '=', 'c.material_id')
            ->where('c.waste_lot_id', $lot->id)->orderByDesc('c.percentage')->get(['m.code as material', 'm.name', 'c.percentage as pct'])
            ->map(fn ($row) => ['material' => $row->material, 'name' => json_decode((string) $row->name, true), 'pct' => (string) $row->pct]);
        $lineage = fn (string $mine, string $other) => DB::table('waste_lot_lineage as g')->join('waste_lots as l', 'l.id', '=', "g.{$other}")
            ->where("g.{$mine}", $lot->id)->orderBy('g.id')
            ->get(['l.ulid', 'l.lot_number', 'l.status', 'g.relation_type', 'g.quantity_kg']);
        $pickup = DB::table('pickup_lots as pl')->join('pickups as p', 'p.id', '=', 'pl.pickup_id')
            ->leftJoin('companies as c', 'c.id', '=', 'p.provider_company_id')->leftJoin('external_partners as xp', 'xp.id', '=', 'p.external_provider_id')
            ->where('pl.waste_lot_id', $lot->id)->orderByDesc('pl.id')
            ->first(['p.ulid', 'p.pickup_number', 'p.status', DB::raw('COALESCE(c.legal_name, xp.legal_name) as provider'), 'pl.line_status', 'pl.departure_weight_kg', 'pl.received_weight_kg']);

        // The listing of the bourse the lot is offered in, while it is a draft or published.
        $listing = DB::table('marketplace_listing_lots as ml')->join('marketplace_listings as l', 'l.id', '=', 'ml.marketplace_listing_id')
            ->where('ml.waste_lot_id', $lot->id)->where('ml.is_active_flag', true)->first(['l.ulid', 'l.listing_number', 'l.status']);

        return (new WasteLotResource($lot))->additional(['meta' => [
            'composition' => $materials,
            'listing' => $listing,
            'parents' => $lineage('child_lot_id', 'parent_lot_id'),
            'children' => $lineage('parent_lot_id', 'child_lot_id'),
            'pickup' => $pickup,
        ]]);
    })->name('lots.show');

    // M2-05: every status change and movement, with the time and the person.
    // Where the lot comes from in production can be given, or corrected, after it was created: the operator on the
    // floor does not always know the OF. Its weight, type and trail do not change.
    Route::put('lots/{lot}/origin', function (Request $request, WasteLot $lot, LotOrigin $origin) {
        abort_unless($request->user()->can('lots.update', $lot->site_id), 403);
        $input = $request->validate(LotOrigin::rules());
        $lot->forceFill($origin->resolve($input, (int) $lot->site_id, (int) $lot->zone_id) + $origin->material($input)
            + ['updated_by_user_id' => $request->user()->id])->save();

        return new WasteLotResource($lot);
    })->name('lots.origin');

    // Why the lot was scrapped (a reason of the company's list, and a note of its own): given or corrected after creation.
    Route::put('lots/{lot}/scrap', function (Request $request, WasteLot $lot) {
        abort_unless($request->user()->can('lots.update', $lot->site_id), 403);
        $current = $lot->scrapReason?->ulid;
        $input = $request->validate([
            // A reason no longer in use stays valid on the lot that already has it.
            'scrap_reason' => ['nullable', 'string', 'ulid', function (string $attribute, mixed $value, Closure $fail) use ($current) {
                $ulid = strtoupper((string) $value);
                if ($ulid !== $current && ! ScrapReason::query()->where('ulid', $ulid)->where('is_active', true)->exists()) {
                    $fail(__('validation.exists', ['attribute' => $attribute]));
                }
            }],
            'scrap_note' => ['nullable', 'string', 'max:500'],
        ]);
        $lot->forceFill([
            'scrap_reason_id' => ScrapReasons::idOf($input['scrap_reason'] ?? null),
            'scrap_note' => ($input['scrap_note'] ?? null) === null ? null : (trim($input['scrap_note']) ?: null),
            'updated_by_user_id' => $request->user()->id,
        ])->save();

        return new WasteLotResource($lot->load('scrapReason'));
    })->name('lots.scrap');

    Route::get('lots/{lot}/events', function (Request $request, WasteLot $lot) {
        abort_unless($request->user()->can('lots.view', $lot->site_id), 403);

        return ['data' => DB::table('waste_lot_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('zones as fz', 'fz.id', '=', 'e.from_zone_id')->leftJoin('zones as tz', 'tz.id', '=', 'e.to_zone_id')
            ->leftJoin('pickups as p', 'p.id', '=', 'e.pickup_id')
            ->where('e.waste_lot_id', $lot->id)->where('e.company_id', $lot->company_id)
            ->orderBy('e.occurred_at')->orderBy('e.id')
            ->get(['e.event_type', 'e.from_status', 'e.to_status', 'e.weight_kg', 'e.payload', 'e.source', 'e.occurred_at',
                'u.first_name', 'u.last_name', 'fz.name as from_zone', 'tz.name as to_zone', 'p.pickup_number'])
            ->map(fn ($row) => [
                'event_type' => $row->event_type, 'from_status' => $row->from_status, 'to_status' => $row->to_status,
                'weight_kg' => $row->weight_kg, 'payload' => json_decode((string) $row->payload, true), 'source' => $row->source,
                'occurred_at' => now()->parse($row->occurred_at, 'UTC')->toIso8601ZuluString('millisecond'),
                'actor' => $row->first_name === null ? null : trim("{$row->first_name} {$row->last_name}"),
                'from_zone' => $row->from_zone, 'to_zone' => $row->to_zone, 'pickup_number' => $row->pickup_number,
            ])];
    })->name('lots.events');

    // M2-02: thermal label, 100 × 50 mm.
    Route::get('lots/{lot}/label', function (Request $request, WasteLot $lot) {
        abort_unless($request->user()->can('lots.print_label', $lot->site_id), 403);
        $pdf = DocumentLanguage::during(DocumentLanguage::of($request), fn () => LotLabel::render($lot));
        LotLabel::recordPrint($lot, $request->user()->id);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="label-'.$lot->lot_number.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    })->name('lots.label');

    Route::post('lots/{lot}/store', function (Request $request, WasteLot $lot, TransitionLot $action, EvaluateStockThresholds $thresholds) {
        abort_unless($request->user()->can('lots.move', $lot->site_id), 403);
        $zone = $request->validate(['zone' => ['nullable', 'string', new TenantExists(Zone::class, fn ($q) => $q->where('site_id', $lot->site_id)->where('is_active', true))]])['zone'] ?? null;
        $zoneId = $zone === null ? null : (int) Zone::query()->where('ulid', strtoupper($zone))->value('id');

        // Storing a lot already stored elsewhere is a move between zones, not a status change.
        $lot = $lot->status === LotStatus::Stored && $zoneId !== null && $zoneId !== $lot->zone_id
            ? DB::transaction(function () use ($lot, $zoneId, $request) {
                $from = $lot->zone_id;
                $lot->forceFill(['zone_id' => $zoneId, 'updated_by_user_id' => $request->user()->id])->save();
                WasteLotEvent::record($lot, 'moved', ['from_zone_id' => $from, 'to_zone_id' => $zoneId, 'user_id' => $request->user()->id]);

                return $lot;
            })
            : $action->handle($lot, LotStatus::Stored, $request->user(), $zoneId);
        $thresholds->forSite($lot->site_id);

        return new WasteLotResource($lot);
    })->name('lots.store-in-zone');

    // M2-04: corrected weighing of a lot still on site. The previous weight stays in the history.
    Route::post('lots/{lot}/weigh', function (Request $request, WasteLot $lot, EvaluateStockThresholds $thresholds) {
        abort_unless($request->user()->can('lots.weigh', $lot->site_id), 403);
        $input = $request->validate([
            'net_weight_kg' => ['required', 'decimal:0,3', 'gte:0'],
            'gross_weight_kg' => ['nullable', 'decimal:0,3', 'gte:0'],
            'tare_weight_kg' => ['nullable', 'decimal:0,3', 'gte:0'],
            // A guess of the person rather than a reading: kept as such, and not accepted where a measure is required.
            'estimated' => ['sometimes', 'boolean'],
            'version' => ['nullable', 'integer'],
        ]);

        $lot = DB::transaction(function () use ($lot, $input, $request) {
            $lot = WasteLot::query()->whereKey($lot->id)->lockForUpdate()->firstOrFail();
            if (! $lot->status->isTransformable()) {
                throw new BusinessRuleViolation('LOT_NOT_WEIGHABLE', 'Only a lot still on site and not yet in a pickup can be weighed again.');
            }
            if (isset($input['version']) && (int) $input['version'] !== $lot->version) {
                throw new BusinessRuleViolation('LOT_VERSION_CONFLICT', 'This lot was modified in the meantime.');
            }
            $previous = $lot->net_weight_kg === null ? null : (string) $lot->net_weight_kg;
            $basis = ($input['estimated'] ?? false) ? 'estimated' : 'measured';
            $lot->forceFill([
                'net_weight_kg' => $input['net_weight_kg'], 'gross_weight_kg' => $input['gross_weight_kg'] ?? null,
                'tare_weight_kg' => $input['tare_weight_kg'] ?? null, 'weight_basis' => $basis, 'updated_by_user_id' => $request->user()->id,
            ])->save();
            WasteLotEvent::record($lot, 'weighed', [
                'weight_kg' => $input['net_weight_kg'], 'gross_weight_kg' => $input['gross_weight_kg'] ?? null,
                'tare_weight_kg' => $input['tare_weight_kg'] ?? null, 'weight_source' => 'manual',
                'payload' => ['previous_weight_kg' => $previous, 'weight_basis' => $basis], 'user_id' => $request->user()->id,
            ]);

            return $lot;
        });
        $thresholds->forSite($lot->site_id);

        return new WasteLotResource($lot);
    })->name('lots.weigh');

    /*
     * How many packages the lot is made of. While the lot is on site it is simply edited (and the pickup that is being
     * prepared follows). Once it has left, it is a correction: a reason is required, the figure the pickup and the
     * authorisation were decided with stays where it is, and the corrected one is kept beside it. Either way the
     * previous and the new count, the person, the time and the reason are in the trail of the lot.
     */
    Route::put('lots/{lot}/packages', function (Request $request, WasteLot $lot, AuthorizationQuota $authorizations) {
        abort_unless($request->user()->can('lots.update', $lot->site_id), 403);
        $input = $request->validate(['package_count' => ['required', 'integer', 'between:1,100000'], 'reason' => ['nullable', 'string', 'max:500']]);

        $lot = DB::transaction(function () use ($lot, $input, $request, $authorizations) {
            $lot = WasteLot::query()->whereKey($lot->id)->lockForUpdate()->firstOrFail();
            if ($lot->packaging_type_id === null) {
                throw new BusinessRuleViolation('LOT_NOT_PACKAGED', "Lot {$lot->lot_number} has no packaging type (loose waste): it has no number of packages.");
            }
            $departed = ! in_array($lot->status, StockQuery::ON_SITE, true);
            $reason = trim((string) ($input['reason'] ?? ''));
            if ($departed && $reason === '') {
                throw ValidationException::withMessages(['reason' => [__('validation.custom.packages.reason')]]);
            }
            $previous = ['package_count' => $lot->package_count, 'confirmed' => (bool) $lot->package_count_confirmed];
            $lot->forceFill(['package_count' => (int) $input['package_count'], 'package_count_confirmed' => true, 'updated_by_user_id' => $request->user()->id])->save();
            WasteLotEvent::record($lot, 'packages_corrected', ['user_id' => $request->user()->id, 'payload' => [
                'previous_package_count' => $previous['package_count'], 'previous_confirmed' => $previous['confirmed'], 'package_count' => (int) $input['package_count'],
                'reason' => $reason === '' ? null : $reason, 'after_departure' => $departed,
            ]]);

            if ($departed) {
                DB::table('pickup_lots')->where('waste_lot_id', $lot->id)->whereIn('line_status', ['loaded', 'received', 'treated'])
                    ->update(['corrected_package_count' => (int) $input['package_count'], 'updated_at' => now()]);

                return $lot;
            }
            // Still on site: a pickup that has not left yet carries the new count, and its authorisation is asked again.
            $lines = DB::table('pickup_lots')->where('waste_lot_id', $lot->id)->where('is_active_flag', true)->where('line_status', 'planned');
            $pickupIds = (clone $lines)->pluck('pickup_id');
            $lines->update(['package_count' => (int) $input['package_count'], 'updated_at' => now()]);
            foreach (Pickup::query()->whereIn('id', $pickupIds)->whereIn('status', [PickupStatus::Requested, PickupStatus::Confirmed])->get() as $pickup) {
                $authorizations->reserve($pickup);
            }

            return $lot;
        });

        return new WasteLotResource($lot);
    })->name('lots.packages');

    /*
     * What the lot is made of, entered or corrected on the lot itself — for a company that does not follow its raw
     * materials or its production, this is where the composition is known. Allowed while the lot is on site (a pickup
     * that has not left follows); once it has left, its pickup and its tracking slip keep what it carried.
     */
    Route::put('lots/{lot}/composition', function (Request $request, WasteLot $lot) {
        abort_unless($request->user()->can('lots.update', $lot->site_id), 403);
        $input = $request->validate([
            // An empty list = the composition is not known.
            'composition' => ['present', 'array'],
            'composition.*.material' => ['required', 'string', Rule::exists('materials', 'code')->where('is_active', true)],
            'composition.*.pct' => ['required', 'decimal:0,2'],
            'version' => ['nullable', 'integer'],
        ]);
        if ($input['composition'] !== []) {
            $request->validate(['composition' => [new ValidComposition]]);
        }

        $lot = DB::transaction(function () use ($lot, $input, $request) {
            $lot = WasteLot::query()->whereKey($lot->id)->lockForUpdate()->firstOrFail();
            if (! in_array($lot->status, StockQuery::ON_SITE, true)) {
                throw new BusinessRuleViolation('LOT_COMPOSITION_FROZEN', "Lot {$lot->lot_number} has left the site: its pickup and its tracking slip keep the composition it left with.");
            }
            if (isset($input['version']) && (int) $input['version'] !== $lot->version) {
                throw new BusinessRuleViolation('LOT_VERSION_CONFLICT', 'This lot was modified in the meantime.');
            }
            $previous = ['label' => $lot->composition_label, 'source' => $lot->composition_source];
            $lines = array_map(fn (array $line) => ['material' => (string) $line['material'], 'pct' => (string) $line['pct']], $input['composition']);
            LotComposition::replace($lot, $lines);
            $lot->forceFill(['updated_by_user_id' => $request->user()->id])->save();
            WasteLotEvent::record($lot, 'composition_changed', ['user_id' => $request->user()->id, 'payload' => [
                'previous' => $previous['label'], 'previous_source' => $previous['source'], 'composition' => $lot->composition_label,
            ]]);

            return $lot;
        });

        return new WasteLotResource($lot);
    })->name('lots.composition');

    // M2-06.
    Route::post('lots/{lot}/split', function (Request $request, WasteLot $lot, TransformLots $action, EvaluateStockThresholds $thresholds) {
        abort_unless($request->user()->can('lots.split', $lot->site_id), 403);
        $input = $request->validate([
            'outputs' => ['required', 'array', 'min:2', 'max:50'],
            'outputs.*.net_weight_kg' => ['required', 'decimal:0,3', 'gt:0'],
            'outputs.*.zone' => ['nullable', 'string', new TenantExists(Zone::class, fn ($q) => $q->where('site_id', $lot->site_id))],
            // The packages of each new lot, as counted after the split; left out = one, marked as a default.
            'outputs.*.package_count' => ['nullable', 'integer', 'between:1,100000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $outputs = array_map(fn (array $o) => ['net_weight_kg' => (string) $o['net_weight_kg'], 'zone' => isset($o['zone']) ? strtoupper($o['zone']) : null,
            'package_count' => isset($o['package_count']) ? (int) $o['package_count'] : null], $input['outputs']);
        $children = $action->split($lot, new SplitWasteLotData($outputs, $input['notes'] ?? null), $request->user());
        $thresholds->forSite($lot->site_id);

        return WasteLotResource::collection($children)->response()->setStatusCode(201);
    })->name('lots.split');

    Route::post('lots/group', function (Request $request, TransformLots $action, EvaluateStockThresholds $thresholds) {
        $input = $request->validate([
            'lots' => ['required', 'array', 'min:2', 'max:200'],
            'lots.*' => ['required', 'string', new TenantExists(WasteLot::class)],
            'zone' => ['required', 'string', new TenantExists(Zone::class)],
            // The packages of the grouped lot, as counted; left out = one, marked as a default.
            'package_count' => ['nullable', 'integer', 'between:1,100000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $ulids = array_map('strtoupper', $input['lots']);
        $siteId = (int) WasteLot::query()->where('ulid', $ulids[0])->value('site_id');
        abort_unless($request->user()->can('lots.group', $siteId), 403);
        $group = $action->group(new GroupWasteLotsData($ulids, strtoupper($input['zone']), $input['notes'] ?? null, isset($input['package_count']) ? (int) $input['package_count'] : null), $request->user());
        $thresholds->forSite($siteId);

        return (new WasteLotResource($group))->response()->setStatusCode(201);
    })->name('lots.group');
});

/*
 * Scrap reasons (motifs de rebut): the company's list, which lots name so they can be counted, weighed and valued per
 * reason. Read by whoever records or reads lots, kept by whoever keeps the company's waste catalogue. A reason a lot
 * names is deactivated, never deleted.
 */
Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    $reasonRules = fn (?ScrapReason $reason = null) => [
        'code' => [$reason ? 'sometimes' : 'required', 'string', 'max:30', 'regex:/^[\pL\pN._\/-]+$/u',
            Rule::unique('scrap_reasons', 'code')->where('company_id', app(TenantContext::class)->companyId())->ignore($reason?->getKey())],
        'label' => [$reason ? 'sometimes' : 'required', 'string', 'max:150'],
        'category' => ['nullable', Rule::enum(ScrapCategory::class)],
        'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        'description' => ['nullable', 'string', 'max:500'],
        'is_active' => ['sometimes', 'boolean'],
    ];
    $reasonValues = function (array $input) {
        if (isset($input['code'])) {
            $input['code'] = mb_strtoupper(trim($input['code']));
        }
        if (isset($input['label'])) {
            $input['label'] = trim($input['label']);
        }
        if (isset($input['color'])) {
            $input['color'] = strtoupper($input['color']);
        }

        return $input;
    };
    /*
     * Each reason with what it weighs: lots, kilograms and (for who may see production costs) the value of their
     * material, inside the sites whose lots the user may read, over an optional period. Only lots as they were produced
     * count (like every statistic of the waste generated): a split or grouped lot stays, closed, beside the lots made from
     * it, and the same scrap would otherwise be counted twice.
     */
    $reasonRows = function (Request $request, Collection $reasons, ?string $from = null, ?string $to = null): Collection {
        $siteIds = app(AccessResolver::class)->siteIdsFor($request->user(), 'lots.view');
        $money = $request->user()->can('production.finance.view');
        $totals = $siteIds === [] ? collect() : DB::table('waste_lots')
            ->where('company_id', app(TenantContext::class)->companyId())->whereNull('deleted_at')->whereNotNull('scrap_reason_id')->where('origin_type', 'created')
            ->when($siteIds !== null, fn ($query) => $query->whereIn('site_id', $siteIds))
            ->when($from, fn ($query, $value) => $query->where('generated_at', '>=', $value))
            ->when($to, fn ($query, $value) => $query->where('generated_at', '<', now()->parse($value)->addDay()->startOfDay()))
            ->groupBy('scrap_reason_id', 'cost_currency_code')
            ->get(['scrap_reason_id', 'cost_currency_code', DB::raw('count(*) as lots'), DB::raw('coalesce(sum(net_weight_kg), 0) as weight_kg'), DB::raw('sum(material_value) as material_value')])
            ->groupBy('scrap_reason_id');
        // Values in another currency at the company's latest rate; one without a rate keeps the total from being added up.
        $rates = ExchangeRates::forCompany(app(TenantContext::class)->companyId());

        return $reasons->map(function (ScrapReason $reason) use ($totals, $money, $rates) {
            $rows = $totals->get($reason->id, collect());
            $valued = $rows->whereNotNull('material_value');
            $converted = $valued->map(fn ($row) => $rates->convert((string) $row->material_value, $row->cost_currency_code, null, 3));
            $total = $rows->isEmpty() ? null : (object) ['lots' => $rows->sum('lots'), 'weight_kg' => $rows->sum('weight_kg'),
                'material_value' => $valued->isEmpty() || $converted->contains(null) ? null : $converted->reduce(fn (string $sum, $value) => bcadd($sum, $value, 3), '0'),
                'currency' => $rates->currency];

            return $reason->summary() + [
                'description' => $reason->description,
                'sort_order' => $reason->sort_order,
                'is_active' => $reason->is_active,
                'lots' => (int) ($total->lots ?? 0),
                'weight_kg' => number_format((float) ($total->weight_kg ?? 0), 3, '.', ''),
                'material_value' => $money && $total !== null && $total->material_value !== null
                    ? ['amount' => number_format((float) $total->material_value, 3, '.', ''), 'currency' => $total->currency] : null,
            ];
        })->values();
    };
    $mayRead = fn (Request $request) => abort_unless(collect(['lots.view', 'lots.create', 'lots.update', 'waste_types.view'])->contains(fn ($permission) => $request->user()->can($permission)), 403);
    $manage = fn (Request $request) => abort_unless($request->user()->can('waste_types.manage'), 403);

    Route::get('scrap-reasons', function (Request $request) use ($mayRead, $reasonRows) {
        $mayRead($request);
        $input = $request->validate(['with_inactive' => ['nullable', 'boolean'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        $reasons = ScrapReason::query()->when(! ($input['with_inactive'] ?? false), fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('code')->get();

        return ['data' => $reasonRows($request, $reasons, $input['from'] ?? null, $input['to'] ?? null)];
    })->name('scrap_reasons.index');

    Route::post('scrap-reasons', function (Request $request) use ($manage, $reasonRules, $reasonValues, $reasonRows) {
        $manage($request);
        $values = $reasonValues($request->validate($reasonRules()));
        $values['sort_order'] = (int) ScrapReason::query()->max('sort_order') + 10;
        $reason = ScrapReason::query()->create($values);

        return response()->json(['data' => $reasonRows($request, collect([$reason]))->first()], 201);
    })->name('scrap_reasons.store');

    // The order the list is shown in, given as every reason's ULID from first to last.
    Route::put('scrap-reasons/order', function (Request $request) use ($manage, $reasonRows) {
        $manage($request);
        $ulids = array_map('strtoupper', $request->validate(['reasons' => ['required', 'array', 'max:500'], 'reasons.*' => ['required', 'string', 'distinct', new TenantExists(ScrapReason::class)]])['reasons']);
        DB::transaction(function () use ($ulids) {
            foreach ($ulids as $index => $ulid) {
                ScrapReason::query()->where('ulid', $ulid)->update(['sort_order' => ($index + 1) * 10]);
            }
        });

        return ['data' => $reasonRows($request, ScrapReason::query()->orderBy('sort_order')->orderBy('code')->get())];
    })->name('scrap_reasons.order');

    Route::put('scrap-reasons/{scrapReason}', function (Request $request, ScrapReason $scrapReason) use ($manage, $reasonRules, $reasonValues, $reasonRows) {
        $manage($request);
        $scrapReason->update($reasonValues($request->validate($reasonRules($scrapReason))));

        return ['data' => $reasonRows($request, collect([$scrapReason]))->first()];
    })->name('scrap_reasons.update');

    // Only a reason no lot names: one in use is deactivated instead, so the lots keep it.
    Route::delete('scrap-reasons/{scrapReason}', function (Request $request, ScrapReason $scrapReason) use ($manage) {
        $manage($request);
        if (WasteLot::withTrashed()->where('scrap_reason_id', $scrapReason->id)->exists()) {
            throw new BusinessRuleViolation('SCRAP_REASON_IN_USE', 'Lots name this reason: deactivate it instead.');
        }
        $scrapReason->delete();

        return response()->noContent();
    })->name('scrap_reasons.destroy');
});
