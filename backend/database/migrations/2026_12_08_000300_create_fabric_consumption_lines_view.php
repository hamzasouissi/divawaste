<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The fabric balance of each OF, one row per OF and fabric (a raw material counted in metres): what the bill of materials
 * planned for its pieces, what its markers planned, what the store issued, what the cutting room cut, and what the waste
 * data says became offcuts (lots without a scrap reason) and defects (lots with one). Read by custom views (DivaBI) as
 * « État de consommation tissus »; nothing writes it.
 */
return new class extends Migration
{
    public const SQL = <<<'SQL'
        SELECT
            o.id * 100000000 + m.id AS id,
            o.company_id,
            o.id AS production_order_id,
            m.id AS raw_material_id,
            o.article_id,
            COALESCE(co.production_client_id, a.production_client_id) AS production_client_id,
            o.quantity_planned AS pieces_planned,
            bom.quantity_per_piece,
            CAST(bom.quantity_per_piece * o.quantity_planned AS DECIMAL(14, 3)) AS planned_m,
            sp.marker_m,
            sp.cut_m,
            sp.spreads,
            sp.first_cut_on,
            sp.last_cut_on,
            cons.issued_m,
            cons.last_issued_on,
            w.offcut_m,
            w.offcut_kg,
            w.defect_m,
            w.defect_kg,
            w.waste_lot_count
        FROM (
            SELECT production_order_id, raw_material_id FROM production_order_consumptions
            UNION SELECT production_order_id, raw_material_id FROM cutting_spreads
            UNION SELECT po.id, am.raw_material_id FROM production_orders po JOIN article_materials am ON am.article_id = po.article_id
            UNION SELECT production_order_id, raw_material_id FROM waste_lots
                WHERE production_order_id IS NOT NULL AND raw_material_id IS NOT NULL AND deleted_at IS NULL
        ) p
        JOIN production_orders o ON o.id = p.production_order_id
        JOIN raw_materials m ON m.id = p.raw_material_id
        JOIN units u ON u.id = m.unit_id AND u.code = 'm'
        JOIN articles a ON a.id = o.article_id
        LEFT JOIN customer_orders co ON co.id = o.customer_order_id
        LEFT JOIN (
            SELECT article_id, raw_material_id, SUM(quantity_per_piece) AS quantity_per_piece FROM article_materials GROUP BY article_id, raw_material_id
        ) bom ON bom.article_id = o.article_id AND bom.raw_material_id = m.id
        LEFT JOIN (
            SELECT production_order_id, raw_material_id,
                CAST(SUM(length_m * layers_planned) AS DECIMAL(14, 3)) AS marker_m,
                CAST(SUM(length_m * COALESCE(layers_done, 0)) AS DECIMAL(14, 3)) AS cut_m,
                COUNT(*) AS spreads, MIN(cut_on) AS first_cut_on, MAX(cut_on) AS last_cut_on
            FROM cutting_spreads GROUP BY production_order_id, raw_material_id
        ) sp ON sp.production_order_id = o.id AND sp.raw_material_id = m.id
        LEFT JOIN (
            SELECT production_order_id, raw_material_id, CAST(SUM(quantity) AS DECIMAL(14, 3)) AS issued_m, MAX(consumed_on) AS last_issued_on
            FROM production_order_consumptions GROUP BY production_order_id, raw_material_id
        ) cons ON cons.production_order_id = o.id AND cons.raw_material_id = m.id
        LEFT JOIN (
            SELECT l.production_order_id, l.raw_material_id,
                CAST(SUM(CASE WHEN l.scrap_reason_id IS NULL AND lu.code = 'm' THEN l.material_quantity END) AS DECIMAL(14, 3)) AS offcut_m,
                CAST(SUM(CASE WHEN l.scrap_reason_id IS NULL THEN l.net_weight_kg END) AS DECIMAL(14, 3)) AS offcut_kg,
                CAST(SUM(CASE WHEN l.scrap_reason_id IS NOT NULL AND lu.code = 'm' THEN l.material_quantity END) AS DECIMAL(14, 3)) AS defect_m,
                CAST(SUM(CASE WHEN l.scrap_reason_id IS NOT NULL THEN l.net_weight_kg END) AS DECIMAL(14, 3)) AS defect_kg,
                COUNT(*) AS waste_lot_count
            FROM waste_lots l LEFT JOIN units lu ON lu.id = l.material_unit_id
            WHERE l.deleted_at IS NULL AND l.origin_type = 'created' AND l.production_order_id IS NOT NULL AND l.raw_material_id IS NOT NULL
            GROUP BY l.production_order_id, l.raw_material_id
        ) w ON w.production_order_id = o.id AND w.raw_material_id = m.id
        WHERE o.kind = 'production'
        SQL;

    public function up(): void
    {
        DB::statement('CREATE OR REPLACE VIEW fabric_consumption_lines AS '.self::SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS fabric_consumption_lines');
    }
};
