<?php

namespace App\Modules\Upcycling\Support;

use App\Modules\Common\Support\ReferenceCodes;
use App\Modules\Production\Models\Article;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Support\CuttingWaste;
use App\Modules\Production\Support\ProductionData;
use App\Modules\Production\Support\ProductionFinance;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Waste\Actions\LotComposition;
use App\Modules\Waste\Models\WasteLot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the API says about upcycling: the articles made from waste with what one piece takes, the upcycling orders with
 * the lots they used, what their products are made of, and the module's figures. Money only for who may see it.
 *
 * - The composition of the products is the weighted average of the lots used (as for a grouping).
 * - Their recycled content is the share of waste in what they are made of: the kilograms of waste used against those of
 *   the other materials consumed (a zip, a label). A material whose weight is unknown leaves it unknown.
 * - The cost of an order is that of production (materials, expenses) plus what the material of its waste was worth.
 */
final class UpcyclingData
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ReferenceCodes $codes,
        private readonly ProductionData $production,
        private readonly ProductionFinance $finance,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function article(Article $article): array
    {
        $inputs = DB::table('article_waste_inputs as i')->join('waste_types as t', 't.id', '=', 'i.waste_type_id')
            ->where('i.article_id', $article->id)->orderBy('i.id')
            ->get(['t.ulid', 't.code', 't.name', 'i.kg_per_piece'])
            ->map(fn ($row) => ['waste_type' => $row->ulid, 'code' => $row->code, 'name' => $this->text($row->name), 'kg_per_piece' => (string) $row->kg_per_piece]);
        $materials = DB::table('article_materials as am')->join('raw_materials as m', 'm.id', '=', 'am.raw_material_id')
            ->where('am.article_id', $article->id)->orderBy('am.id')
            ->get(['m.ulid', 'm.reference', 'm.name', 'm.unit_id', 'am.quantity_per_piece'])
            ->map(fn ($row) => ['material' => $row->ulid, 'reference' => $row->reference, 'name' => $row->name,
                'unit' => $this->codes->code('units', (int) $row->unit_id), 'quantity_per_piece' => (string) $row->quantity_per_piece]);

        return [
            'ulid' => $article->ulid, 'reference' => $article->reference, 'name' => $article->name, 'family' => $article->family,
            'client' => $this->named('production_clients', $article->production_client_id),
            'notes' => $article->notes, 'is_active' => $article->is_active,
            'inputs' => $inputs->values(),
            'waste_kg_per_piece' => bcadd($inputs->reduce(fn (string $sum, array $line) => bcadd($sum, $line['kg_per_piece'], 4), '0'), '0', 4),
            'materials' => $materials->values(),
            'orders' => DB::table('production_orders')->where('article_id', $article->id)->where('kind', 'upcycling')->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function order(ProductionOrder $of, bool $detailed = false): array
    {
        $article = Article::query()->find($of->article_id);
        $used = $this->used([$of->id])->get();
        $usedKg = $this->sum($used, 'weight_kg');
        $perPiece = $article === null ? collect() : DB::table('article_waste_inputs')->where('article_id', $article->id)->pluck('kg_per_piece', 'waste_type_id');
        $data = [
            'ulid' => $of->ulid, 'order_number' => $of->order_number, 'status' => $of->status,
            'article' => $article === null ? null : ['ulid' => $article->ulid, 'reference' => $article->reference, 'name' => $article->name],
            'client' => $this->named('production_clients', $article?->production_client_id),
            'customer_order' => ($order = $of->customer_order_id === null ? null : DB::table('customer_orders')->where('id', $of->customer_order_id)->first(['ulid', 'order_number'])) === null
                ? null : ['ulid' => $order->ulid, 'order_number' => $order->order_number],
            'quantity_planned' => $of->quantity_planned, 'quantity_produced' => $of->quantity_produced,
            'started_on' => $of->started_on?->toDateString(), 'finished_on' => $of->finished_on?->toDateString(), 'notes' => $of->notes,
            'lots_used' => $used->count(),
            'used_kg' => $usedKg,
            // What the planned pieces need, from the article's recipe.
            'needed_kg' => $perPiece->isEmpty() ? null : bcmul((string) $of->quantity_planned, $perPiece->reduce(fn (string $sum, $kg) => bcadd($sum, (string) $kg, 4), '0'), 3),
        ];
        if (! $detailed) {
            return $data;
        }

        $money = (bool) auth()->user()?->can('production.finance.view');
        $production = $this->production->manufacturingOrder($of, detailed: true);
        $types = DB::table('waste_types')->whereIn('id', $perPiece->keys()->merge($used->pluck('waste_type_id'))->unique())->get(['id', 'ulid', 'code', 'name'])->keyBy('id');
        // Waste type by waste type: what the recipe asks for the planned pieces, and what was used.
        $needs = $types->map(function ($type) use ($perPiece, $used, $of) {
            $kg = $perPiece[$type->id] ?? null;

            return ['waste_type' => $type->ulid, 'code' => $type->code, 'name' => $this->text($type->name),
                'kg_per_piece' => $kg === null ? null : (string) $kg,
                'needed_kg' => $kg === null ? null : bcmul((string) $of->quantity_planned, (string) $kg, 3),
                'used_kg' => $this->sum($used->where('waste_type_id', $type->id), 'weight_kg')];
        })->values();
        $other = $this->otherMaterialsKg($of);

        return $data + [
            'needs' => $needs,
            'lots' => $used->map(fn ($row) => $this->usedLot($row, $money))->values(),
            'composition' => $this->composition($used),
            'recycled_content' => [
                'waste_kg' => $usedKg, 'other_kg' => $other['kg'],
                'pct' => bccomp($usedKg, '0', 3) <= 0 || $other['unknown'] ? null : round((float) $usedKg / ((float) $usedKg + (float) $other['kg']) * 100, 1),
                // Materials consumed whose weight is not known (no unit weight): the share cannot be said.
                'unknown_materials' => $other['unknown'],
            ],
            // Kilograms of waste in one piece made.
            'waste_kg_per_piece' => ($of->quantity_produced ?? 0) > 0 ? bcdiv($usedKg, (string) $of->quantity_produced, 4) : null,
            'materials' => $production['materials'],
            'consumptions' => $production['consumptions'],
            'produced_lots' => $production['produced_lots'],
            'produced' => $production['produced'],
            'expenses' => $production['expenses'],
            'finance' => $money && $production['finance'] !== null ? $this->withWaste($production['finance'], $used) : null,
        ];
    }

    /**
     * The lots of waste used by these orders, with their type and where they came from.
     *
     * @param  list<int>  $orderIds
     */
    public function used(array $orderIds)
    {
        return DB::table('production_order_waste_lots as u')->join('waste_lots as l', 'l.id', '=', 'u.waste_lot_id')
            ->join('waste_types as t', 't.id', '=', 'l.waste_type_id')->join('sites as s', 's.id', '=', 'l.site_id')
            ->leftJoin('raw_materials as m', 'm.id', '=', 'l.raw_material_id')->leftJoin('scrap_reasons as r', 'r.id', '=', 'l.scrap_reason_id')
            ->leftJoin('production_orders as src', 'src.id', '=', 'l.production_order_id')
            ->whereIn('u.production_order_id', $orderIds)->orderBy('u.used_on')->orderBy('u.id')
            ->select(['u.production_order_id', 'u.weight_kg', 'u.material_value', 'u.currency_code', 'u.used_on', 'l.id as lot_id', 'l.ulid', 'l.lot_number', 'l.waste_type_id',
                't.ulid as waste_type', 't.code as waste_type_code', 't.name as waste_type_name', 's.name as site_name', 'm.reference as material_reference', 'm.name as material_name',
                'r.code as scrap_code', 'r.label as scrap_label', 'src.ulid as source_order', 'src.order_number as source_order_number']);
    }

    /**
     * The module's figures over a period: waste kept out of disposal, what it became, what it was worth and made.
     *
     * @param  list<int>|null  $siteIds  sites the lots used come from (null: all)
     * @return array<string, mixed>
     */
    public function stats(Carbon $from, Carbon $to, ?array $siteIds): array
    {
        $companyId = $this->context->companyId();
        $used = DB::table('production_order_waste_lots as u')->join('waste_lots as l', 'l.id', '=', 'u.waste_lot_id')
            ->join('waste_types as t', 't.id', '=', 'l.waste_type_id')
            ->where('u.company_id', $companyId)->whereBetween('u.used_on', [$from->toDateString(), $to->toDateString()])
            ->when($siteIds !== null, fn ($query) => $query->whereIn('l.site_id', $siteIds));
        $kg = (string) ((clone $used)->sum('u.weight_kg') ?: '0');
        $byType = (clone $used)->groupBy('t.id', 't.ulid', 't.code', 't.name')->orderByDesc('kg')
            ->get(['t.id', 't.ulid', 't.code', 't.name', DB::raw('SUM(u.weight_kg) as kg'), DB::raw('COUNT(*) as lots')]);
        $disposal = $this->disposalCostPerKg($byType->pluck('id')->all());
        $avoided = '0';
        $avoidedKg = '0';
        foreach ($byType as $row) {
            if (isset($disposal[$row->id])) {
                $avoided = bcadd($avoided, bcmul((string) $row->kg, $disposal[$row->id], 6), 6);
                $avoidedKg = bcadd($avoidedKg, (string) $row->kg, 3);
            }
        }
        $rates = $this->finance->rates();
        $currency = $rates->currency;
        // Each lot in the company's currency at the rate of the day it was used; one that does not convert is left out.
        $value = (clone $used)->whereNotNull('u.material_value')->get(['u.material_value', 'u.currency_code', 'u.used_on'])
            ->reduce(fn (string $sum, $row) => bcadd($sum, $rates->convert((string) $row->material_value, $row->currency_code, $row->used_on, 3) ?? '0', 3), '0');

        $produced = DB::table('produced_lots as p')->join('production_orders as o', 'o.id', '=', 'p.production_order_id')->join('articles as a', 'a.id', '=', 'o.article_id')
            ->where('p.company_id', $companyId)->where('o.kind', 'upcycling')->where('p.status', '!=', 'cancelled')
            ->whereBetween('p.produced_on', [$from->toDateString(), $to->toDateString()]);
        $money = (bool) auth()->user()?->can('production.finance.view');
        $orders = DB::table('production_orders')->where('company_id', $companyId)->where('kind', 'upcycling')
            ->whereIn('id', (clone $used)->select('u.production_order_id')->union((clone $produced)->select('o.id')))->get();
        $figures = $money && $orders->isNotEmpty() ? $this->finance->forOrders($orders->all()) : [];
        $values = collect($figures)->pluck('revenue.produced_value')->filter(fn ($v) => $v !== null);
        // No order priced: the value is not known, rather than nought.
        $revenue = $values->isEmpty() ? null : $values->reduce(fn (string $sum, $v) => bcadd($sum, (string) $v, 3), '0');

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'currency' => $currency,
            'totals' => [
                // Waste made into articles instead of leaving to be treated or disposed of.
                'upcycled_kg' => bcadd($kg, '0', 3),
                'lots_used' => (clone $used)->count(),
                'orders' => $orders->count(),
                'pieces_produced' => (int) (clone $produced)->sum('p.quantity'),
                // What the material of that waste had cost (its scrap value), in the company's currency.
                'material_value' => $money ? bcadd((string) ($value ?: '0'), '0', 3) : null,
                // What disposing of it would have cost, at the price paid per kg for the same waste over the last 12 months.
                'avoided_disposal_cost' => $money && bccomp($avoidedKg, '0', 3) > 0 ? bcadd($avoided, '0', 3) : null,
                'avoided_disposal_kg' => bcadd($avoidedKg, '0', 3),
                // What the pieces made are worth at the price of their orders.
                'produced_value' => $money ? $revenue : null,
            ],
            'by_waste_type' => $byType->map(fn ($row) => ['waste_type' => $row->ulid, 'code' => $row->code, 'name' => $this->text($row->name),
                'kg' => bcadd((string) $row->kg, '0', 3), 'lots' => (int) $row->lots,
                'disposal_cost_per_kg' => $money && isset($disposal[$row->id]) ? bcadd($disposal[$row->id], '0', 4) : null])->values(),
            'by_month' => (clone $used)->groupByRaw("DATE_FORMAT(u.used_on, '%Y-%m')")->orderByRaw("DATE_FORMAT(u.used_on, '%Y-%m')")
                ->get([DB::raw("DATE_FORMAT(u.used_on, '%Y-%m') as month"), DB::raw('SUM(u.weight_kg) as kg')])
                ->map(fn ($row) => ['month' => $row->month, 'kg' => bcadd((string) $row->kg, '0', 3)])->values(),
            'by_article' => (clone $produced)->groupBy('a.ulid', 'a.reference', 'a.name')->orderByDesc('pieces')
                ->get(['a.ulid', 'a.reference', 'a.name', DB::raw('SUM(p.quantity) as pieces')])
                ->map(fn ($row) => ['article' => $row->ulid, 'reference' => $row->reference, 'name' => $row->name, 'pieces' => (int) $row->pieces])->values(),
        ];
    }

    /**
     * What the company paid per kg to have each of these waste types taken away, over the last 12 months: the lines of
     * its pickups that cost money, at their received weight (else their departure weight).
     *
     * @param  list<int>  $typeIds
     * @return array<int, string>
     */
    public function disposalCostPerKg(array $typeIds): array
    {
        if ($typeIds === []) {
            return [];
        }

        return DB::table('pickup_lots as pl')->join('pickups as p', 'p.id', '=', 'pl.pickup_id')->join('waste_lots as l', 'l.id', '=', 'pl.waste_lot_id')
            ->where('p.company_id', $this->context->companyId())->whereIn('l.waste_type_id', $typeIds)
            ->where('pl.net_amount', '<', 0)->where('p.collected_at', '>=', now()->subYear())
            ->groupBy('l.waste_type_id')
            ->get(['l.waste_type_id', DB::raw('-SUM(pl.net_amount) as cost'), DB::raw('SUM(COALESCE(pl.received_weight_kg, pl.departure_weight_kg)) as kg')])
            ->filter(fn ($row) => (float) $row->kg > 0)
            ->mapWithKeys(fn ($row) => [(int) $row->waste_type_id => bcdiv((string) $row->cost, (string) $row->kg, 6)])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function usedLot(object $row, bool $money): array
    {
        return [
            'lot' => $row->ulid, 'lot_number' => $row->lot_number, 'weight_kg' => (string) $row->weight_kg, 'used_on' => $row->used_on,
            'waste_type' => ['ulid' => $row->waste_type, 'code' => $row->waste_type_code, 'name' => $this->text($row->waste_type_name)],
            'site' => $row->site_name,
            // Where the waste came from: the material, the reason it was scrapped, the OF that left it.
            'material' => $row->material_reference === null ? null : ['reference' => $row->material_reference, 'name' => $row->material_name],
            'scrap_reason' => $row->scrap_code === null ? null : ['code' => $row->scrap_code, 'label' => $row->scrap_label],
            'source_order' => $row->source_order === null ? null : ['ulid' => $row->source_order, 'order_number' => $row->source_order_number],
            'composition' => LotComposition::of((int) $row->lot_id),
            'material_value' => $money && $row->material_value !== null ? (string) $row->material_value : null,
            'currency' => $money ? $row->currency_code : null,
        ];
    }

    /**
     * What the products are made of: the composition of the lots used, weighted by the weight of each.
     *
     * @return array{lines: list<array{material: string, pct: string}>, label: string|null, known_kg: string}
     */
    public function composition(Collection $used): array
    {
        $lots = WasteLot::query()->whereIn('id', $used->pluck('lot_id'))->get()->keyBy('id');
        // The weight each lot gave here (a lot used whole: its own weight).
        $weighed = $used->map(fn ($row) => tap($lots[$row->lot_id] ?? null, fn (?WasteLot $lot) => $lot?->setAttribute('net_weight_kg', $row->weight_kg)))->filter()
            ->filter(fn (WasteLot $lot) => LotComposition::of($lot->id) !== []);
        $known = $weighed->reduce(fn (string $sum, WasteLot $lot) => bcadd($sum, (string) $lot->net_weight_kg, 3), '0');
        if (bccomp($known, '0', 3) <= 0) {
            return ['lines' => [], 'label' => null, 'known_kg' => '0.000'];
        }
        $lines = LotComposition::weightedAverage($weighed->values()->all(), $known);

        return ['lines' => $lines, 'label' => implode(' / ', array_map(fn (array $line) => $line['material'].' '.rtrim(rtrim((string) $line['pct'], '0'), '.').'%', $lines)), 'known_kg' => $known];
    }

    /**
     * The kilograms of the other materials the order consumed (production's consumptions), and whether one could not be
     * weighed.
     *
     * @return array{kg: string, unknown: bool}
     */
    private function otherMaterialsKg(ProductionOrder $of): array
    {
        $rows = DB::table('production_order_consumptions as c')->join('raw_materials as m', 'm.id', '=', 'c.raw_material_id')->where('c.production_order_id', $of->id)
            ->get(['c.quantity', 'm.unit_id', 'm.width_cm', 'm.grammage_gsm', 'm.unit_weight_kg']);
        $kg = '0';
        $unknown = false;
        foreach ($rows as $row) {
            $weight = CuttingWaste::kilograms((string) $row->quantity, $this->codes->code('units', (int) $row->unit_id), $row->width_cm, $row->grammage_gsm, $row->unit_weight_kg);
            $weight === null ? $unknown = true : $kg = bcadd($kg, $weight, 6);
        }

        return ['kg' => bcadd($kg, '0', 3), 'unknown' => $unknown];
    }

    /**
     * Production's figures of the order, with the material of its waste counted as a cost (in the company's currency,
     * each lot at the rate of the day it was used; a lot in a currency without a rate is left out and said).
     *
     * @param  array<string, mixed>  $finance
     * @return array<string, mixed>
     */
    private function withWaste(array $finance, Collection $used): array
    {
        $rates = $this->finance->rates();
        $inCurrency = fn ($row) => $row->material_value === null ? null : $rates->convert((string) $row->material_value, $row->currency_code, $row->used_on, 3);
        $waste = bcadd((string) $used->reduce(fn (string $sum, $row) => bcadd($sum, $inCurrency($row) ?? '0', 3), '0'), '0', 3);
        $total = bcadd((string) $finance['total_cost'], $waste, 3);
        $value = $finance['revenue']['produced_value'] ?? null;
        $gain = $value === null ? null : bcsub((string) $value, $total, 3);

        return $finance + ['waste' => [
            'value' => $waste,
            'unvalued_lots' => $used->whereNull('material_value')->count(),
            'other_currency_lots' => $used->filter(fn ($row) => $row->material_value !== null && $inCurrency($row) === null)->count(),
            'total_cost' => $total,
            'gain' => $gain,
            'margin_pct' => $gain === null || bccomp((string) $value, '0', 3) <= 0 ? null : round((float) $gain / (float) $value * 100, 1),
        ]];
    }

    private function sum(Collection $rows, string $column): string
    {
        return bcadd((string) $rows->reduce(fn (string $sum, $row) => bcadd($sum, (string) $row->{$column}, 3), '0'), '0', 3);
    }

    /** @return array{ulid: string, name: string}|null */
    private function named(string $table, ?int $id): ?array
    {
        $row = $id === null ? null : DB::table($table)->where('id', $id)->first(['ulid', 'name']);

        return $row === null ? null : ['ulid' => $row->ulid, 'name' => $row->name];
    }

    /** A name stored for several languages, as the API gives it; a plain name as it is. */
    private function text(mixed $name): mixed
    {
        $decoded = is_string($name) ? json_decode($name, true) : null;

        return is_array($decoded) ? $decoded : $name;
    }
}
