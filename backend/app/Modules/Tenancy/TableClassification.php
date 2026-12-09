<?php

namespace App\Modules\Tenancy;

/**
 * Every database table must be classified (blueprint §3.2). Enforced by SchemaClassificationTest:
 * add each new table here in the same change as its migration.
 */
final class TableClassification
{
    public const ROOT = ['companies'];

    /** company_id NOT NULL + BelongsToCompany */
    public const TENANT = [
        'company_textile_activities', 'company_users', 'number_sequences', 'sites', 'zones',
        'zone_capacities', 'zone_accepted_waste_types', 'zone_accepted_colors', 'packaging_volumes', 'capacity_alerts', 'partner_requirements',
        'user_role_assignments', 'user_invitations', 'company_subscriptions', 'invoices',
        'invoice_items', 'payments', 'waste_types', 'waste_tolerance_rules', 'stock_thresholds', 'devices', 'sync_operations', 'waste_lots',
        'waste_lot_compositions', 'lot_tags', 'waste_lot_operations', 'waste_lot_lineage', 'waste_lot_events', 'scrap_reasons',
        // Provider-owned, read by industrials through the directory.
        'provider_profiles', 'provider_accepted_wastes', 'provider_accreditations', 'provider_partnerships',
        // Owned by the industrial: partners that have no account on the platform.
        'external_partners',
        'waste_authorizations', 'waste_authorization_limits',
        // The company's exchange rates, into its currency.
        'exchange_rates',
        'production_clients', 'production_suppliers', 'raw_materials', 'raw_material_batches', 'articles', 'article_materials',
        'customer_orders', 'customer_order_lines', 'production_orders', 'production_order_steps', 'production_order_consumptions',
        'size_grids', 'cutting_spreads', 'sizes', 'raw_material_waste_types',
        // A view (one row per OF and fabric), read by custom views.
        'fabric_consumption_lines',
        'produced_lots', 'production_order_expenses', 'customer_order_invoices',
        // Upcycling: what an upcycled article takes of each waste type, and the waste lots an upcycling order used.
        'article_waste_inputs', 'production_order_waste_lots',
        // Its catalogue: the public link, a sheet per product with its photos, and the requests of buyers.
        'upcycling_catalogues', 'catalogue_products', 'catalogue_product_photos', 'catalogue_requests',
        // Party-shared: owner company_id + provider/transporter columns.
        'pickups', 'pickup_lots',
        // The bourse: owned by the seller; negotiations and proposals shared with their buyer.
        'marketplace_listings', 'marketplace_listing_lots', 'marketplace_negotiations', 'marketplace_proposals',
        // Contracts with receivers and transporters: owned by the company, read by the provider they name.
        'contracts', 'contract_prices', 'contract_charges',
        'documents',
        'document_waste_lots',
        'document_signatures',
        'hazardous_waste_manifests',
        'annual_declarations',
        'production_volumes',
        'waste_daily_stats',
        'generated_reports', 'report_schedules',
        'notification_preferences',
    ];

    /** company_id NULL = platform row */
    public const MIXED = ['roles', 'stored_files', 'notifications', 'notification_logs', 'audit_logs', 'color_families', 'production_steps'];

    public const GLOBAL = [
        'currencies', 'countries', 'tax_rates', 'textile_activities', 'legal_documents', 'zone_types',
        'packaging_types', 'units', 'waste_families', 'materials', 'treatment_channels',
        'regulatory_waste_codes', 'waste_catalog_items', 'accreditation_types', 'subscription_plans',
        'subscription_plan_prices', 'permissions', 'role_has_permissions', 'regulatory_operators',
    ];

    public const SYSTEM = [
        'users', 'password_reset_tokens', 'personal_access_tokens', 'legal_acceptances',
        'invoice_number_sequences', 'model_has_roles', 'model_has_permissions', 'failed_jobs', 'job_batches',
        'migrations',
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [...self::ROOT, ...self::TENANT, ...self::MIXED, ...self::GLOBAL, ...self::SYSTEM];
    }
}
