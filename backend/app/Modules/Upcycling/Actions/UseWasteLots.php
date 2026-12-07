<?php

namespace App\Modules\Upcycling\Actions;

use App\Modules\Common\Exceptions\BusinessRuleViolation;
use App\Modules\Identity\Models\User;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Waste\Actions\TransformLots;
use App\Modules\Waste\Actions\TransitionLot;
use App\Modules\Waste\DTOs\SplitWasteLotData;
use App\Modules\Waste\Enums\LotStatus;
use App\Modules\Waste\Models\WasteLot;
use Illuminate\Support\Facades\DB;

/**
 * An upcycling order uses waste lots. Each lot is used whole: when only a part of it is needed, that part is split off
 * first (the rest stays where it is, a lot of its own). The lot used is closed as "upcycled" and linked to the order,
 * with its weight and what its material was worth then. A lot never comes back: the order is its last step.
 *
 * Only lots on the site, weighed and not hazardous can be used, on the sites where the user may change lots.
 */
final class UseWasteLots
{
    public function __construct(private readonly TransformLots $transform, private readonly TransitionLot $transition) {}

    /**
     * @param  list<array{lot: string, weight_kg?: string|null}>  $lines
     * @param  list<int>|null  $siteIds  where the user may change lots (null: everywhere)
     * @return list<WasteLot> the lots used
     */
    public function handle(ProductionOrder $of, array $lines, User $actor, ?array $siteIds, ?string $usedOn = null): array
    {
        if ($of->kind !== 'upcycling') {
            throw new BusinessRuleViolation('NOT_AN_UPCYCLING_ORDER', 'Only an upcycling order uses waste lots.');
        }
        if (in_array($of->status, ['completed', 'cancelled'], true)) {
            throw new BusinessRuleViolation('UPCYCLING_ORDER_CLOSED', 'This order is completed or cancelled: it uses no more lots.');
        }

        return DB::transaction(function () use ($of, $lines, $actor, $siteIds, $usedOn) {
            $used = [];
            foreach ($lines as $line) {
                $lot = WasteLot::query()->where('ulid', strtoupper($line['lot']))->lockForUpdate()->first();
                if ($lot === null || ($siteIds !== null && ! in_array((int) $lot->site_id, $siteIds, true))) {
                    throw new BusinessRuleViolation('LOT_NOT_FOUND', "Lot {$line['lot']} is not one this user can use.");
                }
                $this->assertUsable($lot);
                $weight = isset($line['weight_kg']) ? (string) $line['weight_kg'] : (string) $lot->net_weight_kg;
                $comparison = bccomp($weight, (string) $lot->net_weight_kg, 3);
                if (bccomp($weight, '0', 3) <= 0 || $comparison > 0) {
                    throw new BusinessRuleViolation('UPCYCLING_WEIGHT', "Lot {$lot->lot_number} weighs {$lot->net_weight_kg} kg: up to that can be used.");
                }
                if ($comparison < 0) {
                    // A part of the lot: split off what is used, the rest stays a lot in the same zone.
                    [$lot] = $this->transform->split($lot, new SplitWasteLotData([
                        ['net_weight_kg' => $weight, 'zone' => null],
                        ['net_weight_kg' => bcsub((string) $lot->net_weight_kg, $weight, 3), 'zone' => null],
                    ], __('upcycling.split_note', ['order' => $of->order_number])), $actor);
                    $lot = WasteLot::query()->whereKey($lot->id)->lockForUpdate()->firstOrFail();
                }

                DB::table('production_order_waste_lots')->insert([
                    'company_id' => $of->getAttribute('company_id'), 'production_order_id' => $of->id, 'waste_lot_id' => $lot->id,
                    'weight_kg' => $lot->net_weight_kg, 'material_value' => $lot->getAttribute('material_value'), 'currency_code' => $lot->getAttribute('cost_currency_code'),
                    'used_on' => $usedOn ?? now()->toDateString(), 'user_id' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $used[] = $this->transition->handle($lot, LotStatus::Closed, $actor, closedReason: 'upcycled');
            }
            // The order has begun once it uses its first lot.
            if ($of->status === 'planned' || $of->started_on === null) {
                $of->forceFill(['status' => $of->status === 'planned' ? 'in_progress' : $of->status, 'started_on' => $of->started_on ?? ($usedOn ?? now()->toDateString())])->save();
            }

            return $used;
        });
    }

    private function assertUsable(WasteLot $lot): void
    {
        if (! $lot->status->isTransformable()) {
            throw new BusinessRuleViolation('LOT_NOT_ON_SITE', "Lot {$lot->lot_number} is no longer on the site.");
        }
        if ($lot->net_weight_kg === null || bccomp((string) $lot->net_weight_kg, '0', 3) <= 0) {
            throw new BusinessRuleViolation('LOT_NOT_WEIGHED', "Lot {$lot->lot_number} must be weighed before it is used.");
        }
        // A hazardous waste follows its own regulated channel: it is not made into articles here.
        if ($lot->is_hazardous) {
            throw new BusinessRuleViolation('LOT_HAZARDOUS', "Lot {$lot->lot_number} is hazardous.");
        }
        if (DB::table('production_order_waste_lots')->where('waste_lot_id', $lot->id)->exists()) {
            throw new BusinessRuleViolation('LOT_ALREADY_USED', "Lot {$lot->lot_number} is already used.");
        }
    }
}
