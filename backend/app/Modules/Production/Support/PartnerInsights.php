<?php

namespace App\Modules\Production\Support;

use App\Modules\Common\Support\ReferenceCodes;
use App\Modules\Production\Models\ProductionClient;
use App\Modules\Production\Models\ProductionSupplier;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a client or a supplier weighs in the production: for a client, the OFs made for it (through its orders or the
 * articles made for it), the pieces, the fabric cut and the waste it left, and, for who may see money, what they cost
 * and earned; for a supplier, its materials, its deliveries, where they went and the waste its fabrics left.
 */
final class PartnerInsights
{
    public function __construct(private readonly TenantContext $context, private readonly ProductionData $data, private readonly ProductionFinance $finance,
        private readonly CuttingPlan $plan, private readonly ReferenceCodes $codes) {}

    /**
     * @return array<string, mixed>
     */
    public function client(ProductionClient $client): array
    {
        $companyId = $this->context->companyId();
        // Its OFs: those of its orders, and those of the articles made for it when they belong to no order.
        $orders = DB::table('production_orders as o')->join('articles as a', 'a.id', '=', 'o.article_id')->leftJoin('customer_orders as co', 'co.id', '=', 'o.customer_order_id')
            ->where('o.company_id', $companyId)->where('o.kind', 'production')
            ->whereRaw('COALESCE(co.production_client_id, a.production_client_id) = ?', [$client->id])
            ->orderByDesc(DB::raw('COALESCE(o.started_on, o.finished_on)'))->orderByDesc('o.id')
            ->get(['o.id', 'o.ulid', 'o.order_number', 'o.article_id', 'o.customer_order_id', 'o.quantity_planned', 'o.quantity_produced', 'o.status', 'o.started_on', 'o.finished_on',
                'a.ulid as article_ulid', 'a.reference as article_reference', 'a.name as article_name']);
        $ids = $orders->pluck('id')->map(fn ($id) => (int) $id)->all();
        $money = $this->data->money();
        $finance = $this->finance->forOrders($orders);
        $cut = $this->plan->cutTotals($ids, null, 'order');
        $offcuts = $this->offcuts('production_order_id', $ids);
        $produced = fn ($order) => $finance[$order->id]['produced'] ?? ['quantity' => $order->quantity_produced, 'delivered' => null];
        $add = fn (Collection $rows, callable $value) => $rows->reduce(fn (string $sum, $row) => bcadd($sum, (string) ($value($row) ?? '0'), 3), '0');

        // Pieces delivered and OFs started, month by month.
        $monthly = [];
        foreach (DB::table('produced_lots')->whereIn('production_order_id', $ids)->where('status', '!=', 'cancelled')
            ->selectRaw("DATE_FORMAT(COALESCE(delivered_on, produced_on), '%Y-%m') as month, SUM(CASE WHEN status = 'delivered' THEN quantity ELSE 0 END) as delivered, SUM(quantity) as produced")
            ->groupBy('month')->get() as $row) {
            if ($row->month !== null) {
                $monthly[$row->month] = ['pieces_produced' => (int) $row->produced, 'pieces_delivered' => (int) $row->delivered];
            }
        }
        foreach ($orders as $order) {
            if ($order->started_on !== null) {
                $month = substr((string) $order->started_on, 0, 7);
                $monthly[$month]['orders_started'] = ($monthly[$month]['orders_started'] ?? 0) + 1;
            }
        }
        foreach ($this->plan->cutTotals($ids, null, 'month') as $month => $row) {
            if ($month !== '') {
                $monthly[$month]['cutting_waste_kg'] = $row['waste_kg'];
            }
        }

        $articles = $orders->groupBy('article_id')->map(fn (Collection $rows) => [
            'ulid' => $rows->first()->article_ulid, 'reference' => $rows->first()->article_reference, 'name' => $rows->first()->article_name,
            'orders' => $rows->count(), 'pieces_planned' => (int) $rows->sum('quantity_planned'),
            'pieces_produced' => (int) $rows->sum(fn ($order) => $produced($order)['quantity'] ?? 0),
            'cutting_waste_kg' => $rows->reduce(fn (string $sum, $order) => bcadd($sum, $cut[$order->id]['waste_kg'] ?? '0', 3), '0'),
        ])->sortByDesc('pieces_planned')->values();

        $fabric = $add(collect($cut), fn ($row) => $row['fabric_kg']);
        $waste = $add(collect($cut), fn ($row) => $row['waste_kg']);
        $withGain = collect($finance)->filter(fn ($figures) => $figures['gain']['amount'] !== null);

        return [
            'party' => $this->party($client),
            'summary' => [
                'orders' => $orders->count(),
                'by_status' => $orders->countBy('status')->all(),
                'articles' => $articles->count(),
                'customer_orders' => DB::table('customer_orders')->where('company_id', $companyId)->where('production_client_id', $client->id)->count(),
                'pieces_planned' => (int) $orders->sum('quantity_planned'),
                'pieces_produced' => (int) $orders->sum(fn ($order) => $produced($order)['quantity'] ?? 0),
                'pieces_delivered' => (int) $orders->sum(fn ($order) => $produced($order)['delivered'] ?? 0),
                'first_started_on' => $orders->pluck('started_on')->filter()->min(), 'last_started_on' => $orders->pluck('started_on')->filter()->max(),
                'cut_orders' => count($cut), 'fabric_kg' => $fabric, 'cutting_waste_kg' => $waste, 'waste_pct' => $this->pct($waste, $fabric),
                'offcut_lots' => $offcuts['lots'], 'offcut_kg' => $offcuts['kg'],
                'money' => ! $money ? null : [
                    'currency' => $this->finance->currency(),
                    'material_cost' => $add(collect($finance), fn ($figures) => $figures['material_cost']['total']),
                    'expenses' => $add(collect($finance), fn ($figures) => $figures['expenses']['total']),
                    'total_cost' => $add(collect($finance), fn ($figures) => $figures['total_cost']),
                    'revenue' => $add($withGain, fn ($figures) => $figures['gain']['revenue']),
                    'gain' => $add($withGain, fn ($figures) => $figures['gain']['amount']),
                    'orders_with_gain' => $withGain->count(),
                ],
            ],
            'monthly' => $this->months($monthly),
            'articles' => $articles->take(50)->all(),
            'orders' => $orders->take(100)->map(fn ($order) => [
                'ulid' => $order->ulid, 'order_number' => $order->order_number, 'status' => $order->status,
                'article' => ['ulid' => $order->article_ulid, 'reference' => $order->article_reference, 'name' => $order->article_name],
                'quantity_planned' => (int) $order->quantity_planned, 'quantity_produced' => $produced($order)['quantity'],
                'started_on' => $order->started_on, 'finished_on' => $order->finished_on,
                'cutting_waste_kg' => $cut[$order->id]['waste_kg'] ?? null,
                'total_cost' => $money ? ($finance[$order->id]['total_cost'] ?? null) : null,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function supplier(ProductionSupplier $supplier): array
    {
        $companyId = $this->context->companyId();
        $money = $this->data->money();
        // Lots bought in another currency count at the rate of the day they were received.
        $rates = $this->finance->rates();
        // What it delivered, and the materials it supplies: those delivered by it, and those it is the supplier of.
        $batches = $this->data->batches()->where('b.company_id', $companyId)->where('b.production_supplier_id', $supplier->id)
            ->orderByDesc('b.received_on')->orderByDesc('b.id')->get();
        $materialIds = DB::table('raw_materials')->where('company_id', $companyId)
            ->where(fn ($query) => $query->where('production_supplier_id', $supplier->id)->orWhereIn('id', $batches->pluck('raw_material_id')->unique()->all()))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $materials = DB::table('raw_materials')->whereIn('id', $materialIds)->get(['id', 'ulid', 'reference', 'name', 'unit_id', 'width_cm', 'grammage_gsm', 'grammage_estimated', 'unit_weight_kg'])->keyBy('id');

        // Its share of what the OFs consumed: what came from its lots, and what came from no known lot of a material it supplies.
        $consumed = DB::table('production_order_consumptions as c')->leftJoin('raw_material_batches as b', 'b.id', '=', 'c.raw_material_batch_id')
            ->where('c.company_id', $companyId)->whereIn('c.raw_material_id', $materialIds)
            ->where(fn ($query) => $query->whereNull('c.raw_material_batch_id')->orWhere('b.production_supplier_id', $supplier->id))
            ->get(['c.production_order_id', 'c.raw_material_id', 'c.quantity']);
        $cut = $this->plan->cutTotals(null, $materialIds, 'material');
        $offcuts = $this->offcuts('raw_material_id', $materialIds, byKey: true);
        $kg = function (int $materialId, string $quantity) use ($materials): ?string {
            $material = $materials[$materialId] ?? null;

            return $material === null ? null : CuttingWaste::kilograms($quantity, $this->codes->code('units', (int) $material->unit_id), $material->width_cm, $material->grammage_gsm, $material->unit_weight_kg);
        };
        $byMaterial = $consumed->groupBy('raw_material_id');

        $monthly = [];
        foreach ($batches as $batch) {
            if ($batch->received_on === null) {
                continue;
            }
            $month = substr((string) $batch->received_on, 0, 7);
            $monthly[$month]['lots'] = ($monthly[$month]['lots'] ?? 0) + 1;
            if ($money) {
                $monthly[$month]['purchase_value'] = bcadd($monthly[$month]['purchase_value'] ?? '0', ProductionFinance::lotPurchaseValueIn($batch, $rates) ?? '0', 3);
            }
        }
        foreach ($this->plan->cutTotals(null, $materialIds, 'month') as $month => $row) {
            if ($month !== '') {
                $monthly[$month]['cutting_waste_kg'] = $row['waste_kg'];
            }
        }

        $rows = $materials->map(function ($material) use ($batches, $byMaterial, $cut, $offcuts, $kg, $money, $rates) {
            $lots = $batches->where('raw_material_id', $material->id);
            $taken = $byMaterial->get($material->id, collect());
            $quantity = $taken->reduce(fn (string $sum, $row) => bcadd($sum, (string) $row->quantity, 3), '0');

            return [
                'ulid' => $material->ulid, 'reference' => $material->reference, 'name' => $material->name, 'unit' => $this->codes->code('units', (int) $material->unit_id),
                'grammage_gsm' => $material->grammage_gsm === null ? null : (string) $material->grammage_gsm, 'grammage_estimated' => (bool) $material->grammage_estimated,
                'lots' => $lots->count(), 'last_received_on' => $lots->pluck('received_on')->filter()->max(),
                'received' => $lots->contains(fn ($batch) => $batch->quantity !== null) ? $lots->reduce(fn (string $sum, $batch) => bcadd($sum, (string) ($batch->quantity ?? '0'), 3), '0') : null,
                'consumed' => $quantity, 'consumed_kg' => $kg((int) $material->id, $quantity), 'orders' => $taken->pluck('production_order_id')->unique()->count(),
                'cutting_waste_kg' => $cut[$material->id]['waste_kg'] ?? null, 'offcut_kg' => $offcuts['by_key'][$material->id] ?? null,
                'purchase_value' => $money ? $lots->reduce(fn (string $sum, $batch) => bcadd($sum, ProductionFinance::lotPurchaseValueIn($batch, $rates) ?? '0', 3), '0') : null,
                'average_unit_cost' => $money ? ProductionFinance::averageUnitCost($lots, $rates) : null,
            ];
        })->sortByDesc(fn (array $row) => [$row['lots'], (float) $row['consumed']])->values();

        $consumedKg = $consumed->reduce(fn (string $sum, $row) => bcadd($sum, $kg((int) $row->raw_material_id, (string) $row->quantity) ?? '0', 3), '0');
        $fabric = collect($cut)->reduce(fn (string $sum, array $row) => bcadd($sum, $row['fabric_kg'], 3), '0');
        $waste = collect($cut)->reduce(fn (string $sum, array $row) => bcadd($sum, $row['waste_kg'], 3), '0');

        return [
            'party' => $this->party($supplier),
            'summary' => [
                'materials' => count($materialIds), 'received_lots' => $batches->count(),
                'first_received_on' => $batches->pluck('received_on')->filter()->min(), 'last_received_on' => $batches->pluck('received_on')->filter()->max(),
                'orders' => $consumed->pluck('production_order_id')->unique()->count(), 'consumed_kg' => $consumedKg,
                'fabric_kg' => $fabric, 'cutting_waste_kg' => $waste, 'waste_pct' => $this->pct($waste, $fabric),
                'offcut_lots' => $offcuts['lots'], 'offcut_kg' => $offcuts['kg'],
                'money' => ! $money ? null : [
                    'currency' => $rates->currency,
                    'purchase_value' => $batches->reduce(fn (string $sum, $batch) => bcadd($sum, ProductionFinance::lotPurchaseValueIn($batch, $rates) ?? '0', 3), '0'),
                    // Without a price, or in a currency the company has no rate for.
                    'unpriced_lots' => $batches->filter(fn ($batch) => ProductionFinance::lotUnitCostIn($batch, $rates) === null)->count(),
                ],
            ],
            'monthly' => $this->months($monthly),
            'materials' => $rows->take(100)->all(),
            'batches' => $batches->take(100)->map(fn ($batch) => [
                'ulid' => $batch->ulid, 'batch_number' => $batch->batch_number, 'received_on' => $batch->received_on,
                'material' => isset($materials[$batch->raw_material_id]) ? ['ulid' => $materials[$batch->raw_material_id]->ulid, 'reference' => $materials[$batch->raw_material_id]->reference,
                    'name' => $materials[$batch->raw_material_id]->name, 'unit' => $this->codes->code('units', (int) $materials[$batch->raw_material_id]->unit_id)] : null,
                'quantity' => $batch->quantity === null ? null : (string) $batch->quantity,
                'purchase_value' => $money ? ProductionFinance::lotPurchaseValue($batch) : null, 'currency_code' => $money ? $batch->currency_code : null,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function party(ProductionClient|ProductionSupplier $party): array
    {
        return $party->only(['ulid', 'code', 'name', 'country_code', 'contact_name', 'email', 'phone', 'notes', 'is_active']);
    }

    /**
     * The offcuts (waste lots) of some OFs or some materials: how many, and the kg of those weighed.
     *
     * @param  list<int>  $ids
     * @return array{lots: int, kg: string, by_key: array<int, string>}
     */
    private function offcuts(string $column, array $ids, bool $byKey = false): array
    {
        if ($ids === []) {
            return ['lots' => 0, 'kg' => '0', 'by_key' => []];
        }
        $rows = DB::table('waste_lots')->where('company_id', $this->context->companyId())->whereIn($column, $ids)->whereNull('deleted_at')->where('origin_type', 'created')
            ->groupBy($column)->selectRaw("{$column} as k, COUNT(*) as lots, COALESCE(SUM(net_weight_kg), 0) as kg")->get();

        return ['lots' => (int) $rows->sum('lots'), 'kg' => $rows->reduce(fn (string $sum, $row) => bcadd($sum, (string) $row->kg, 3), '0'),
            'by_key' => $byKey ? $rows->mapWithKeys(fn ($row) => [(int) $row->k => bcadd((string) $row->kg, '0', 3)])->all() : []];
    }

    private function pct(string $part, string $whole): ?string
    {
        return bccomp($whole, '0', 3) > 0 ? CuttingWaste::round(bcdiv(bcmul($part, '100', 6), $whole, 6), 1) : null;
    }

    /**
     * Month by month, oldest first, every month between the first and the last that has something.
     *
     * @param  array<string, array<string, mixed>>  $months
     * @return list<array<string, mixed>>
     */
    private function months(array $months): array
    {
        if ($months === []) {
            return [];
        }
        ksort($months);
        $out = [];
        $month = new \DateTimeImmutable(array_key_first($months).'-01');
        $last = new \DateTimeImmutable(array_key_last($months).'-01');
        while ($month <= $last) {
            $key = $month->format('Y-m');
            $out[] = ['month' => $key] + ($months[$key] ?? []);
            $month = $month->modify('+1 month');
        }

        return $out;
    }
}
