/** API contracts, as returned by the Laravel resources. Decimals are strings (exact), dates ISO 8601 UTC. */

export type Localized = Record<string, string>;
export type CompanyType = 'industrial' | 'provider' | 'brand';
export type CompanyStatus = 'pending_verification' | 'pending_approval' | 'active' | 'rejected' | 'suspended' | 'closed';

export interface Membership {
  company: string;
  legal_name: string;
  company_type: CompanyType;
  status: CompanyStatus;
  reason: string | null;
}

export interface Me {
  ulid: string;
  first_name: string;
  last_name: string;
  email: string;
  phone: string | null;
  locale: string;
  email_verified: boolean;
  two_factor_enabled: boolean;
  platform_roles: string[];
  platform_permissions: string[];
  memberships: Membership[];
}

export interface Company {
  ulid: string;
  company_type: CompanyType;
  status: CompanyStatus;
  legal_name: string;
  trade_name: string | null;
  tax_id: string | null;
  vat_number: string | null;
  country: string;
  currency_code: string;
  timezone: string;
  address_line1: string | null;
  address_line2: string | null;
  city: string | null;
  postal_code: string | null;
  region: string | null;
  phone: string | null;
  email: string | null;
  billing_email: string | null;
  has_logo: boolean;
  activities: string[];
  weight_variance_threshold_pct: string;
  /** The marker efficiency (%) a fabric is cut with when its article does not say its own. */
  cutting_efficiency_pct: string;
  /** Parts of the product the company uses: a module that is off hides its menu, fields and help. */
  modules?: Record<CompanyModule, boolean>;
  /** Answers to the first onboarding questions; null until answered. */
  profile?: Record<CompanyProfileKey, boolean> | null;
  /** What the company makes: its zones, waste families and catalogue follow it. */
  industry?: CompanyIndustry;
  submitted_at: string | null;
  approved_at: string | null;
}

export type CompanyModule = 'production' | 'production_finance' | 'marketplace' | 'contracts' | 'authorizations' | 'colors' | 'workshop' | 'upcycling';
export type CompanyProfileKey = 'erp' | 'production' | 'hazardous' | 'customs' | 'marketplace';
export type CompanyIndustry = 'textile' | 'agriculture' | 'food' | 'metal' | 'plastics' | 'chemicals' | 'construction' | 'other';
export const COMPANY_INDUSTRIES: readonly CompanyIndustry[] = ['textile', 'agriculture', 'food', 'metal', 'plastics', 'chemicals', 'construction', 'other'];

export interface AccessSite {
  ulid: string;
  code: string;
  name: string;
  is_active: boolean;
  permissions: string[];
}

export interface Access {
  company: Company;
  roles: { name: string; label: Localized | null; site: string | null }[];
  company_permissions: string[];
  sites: AccessSite[];
}

/**
 * One limit answered on its own, in its own unit. Limits are never merged: the percentage of a weight says nothing
 * about a number of packages.
 * - 'respected' / 'warning' (alert percentage reached) / 'exceeded' on what is known;
 * - 'unverifiable': what is known is below the limit but a quantity is missing (`missing_lots`). Never read as respected.
 */
export interface LimitResult {
  /**
   * Authorisation: weight, lots, `packages:<packaging>` (one limit per packaging), packages (one quantity the document
   * says its packagings share), unlisted (lots no packaging limit can count). Zone: space, load. Site: site_load.
   * Stock limit: stock.
   */
  key: string;
  /** The packaging of a limit stated for one packaging. */
  packaging_type?: string;
  unit: 'kg' | 't' | 'piece' | 'l' | 'm3' | 'package' | 'lot';
  /** Absent for a maximum. 'minimum': a quantity to reach (`min`, `shortfall`); 'packaging': a packaging asked for. */
  kind?: 'minimum' | 'packaging';
  /** The room of a zone only: how it is measured, in packages per packaging or in volume. Never both. */
  method?: 'packaging' | 'volume';
  /** Within this one limit. For packages: the share of the room the packagings use together. */
  pct: number | null;
  outcome: 'respected' | 'warning' | 'exceeded' | 'unverifiable';
  /** Whether a failed answer refuses the operation (authorisations) or only alerts (zones, stock limits). */
  blocking: boolean;
  missing_count: number;
  missing_lots: string[];
  used?: string | number;
  max?: string | number;
  remaining?: string | number;
  excess?: string | number | null;
  /** A minimum: what must be reached, and what is still missing to reach it (null once reached). */
  min?: string | number;
  shortfall?: string | number | null;
  /** A requirement of a provider: how many lots of the collection it concerns, and the rule as it stood. */
  lots?: number;
  rule?: {
    channel: string | null; family: string | null; catalog_item: string | null; notes: string | null; source?: 'provider' | 'internal'; contract_reference?: string | null; needs_review?: boolean;
    /** One of the company's own waste types (requirements the company wrote down). */
    waste_type?: { code: string; name: string } | null;
    /** 'family': every lot of the family except those of a type with its own requirement; 'type': the lots of one type. */
    scope?: 'family' | 'type';
    /** A requirement of one type that also counts its lots in the family's. */
    adds_to_family?: boolean;
  };
  /** A family requirement: lots of a type whose own requirement answers instead. */
  own_rule_lots?: string[];
  /** At loading: lots of the request this requirement concerned that stayed on site. */
  left_lots?: string[];
  /** At loading: the same requirement as it was answered when the pickup was requested (null if it changed since). */
  at_request?: { outcome: LimitResult['outcome']; used: string | number | null; outside_count: number | null } | null;
  /** A requirement: 'provider' = published by the provider itself; 'internal' = written down by the company, not confirmed by the partner. */
  source?: 'provider' | 'internal';
  /** Packages, per packaging the limit names. */
  lines?: { packaging_type: string; used: number; max: number; remaining: number; excess: number | null }[];
  /** Lots a package limit does not concern because another limit of the same document covers them. */
  outside_count?: number;
  outside_lots?: string[];
}

/** How full a zone is: counted from the lots it holds, never stored. */
export interface ZoneFill {
  /** 'space' (packages against the room, or cubic metres) and 'load' (kilograms), each when the zone states it. Empty = no limit at all. */
  constraints: LimitResult[];
  outcome: LimitResult['outcome'] | null;
  quantity_kg: string;
  lots: number;
  /** Lots of a waste type or colour the zone is not meant for. */
  misplaced: number;
  alert_level: 'warning' | 'exceeded' | null;
  /** Packages per packaging ('' = loose lots, which have none and are counted as lots). */
  packages?: Record<string, number>;
  /** Lots that only carry the default of one package nobody confirmed. */
  unconfirmed_lots?: number;
  unweighed_lots?: number;
  /** Zones measured in volume: what takes the room, per packaging ('' = loose waste). */
  volume?: { used_m3: string; lines: { packaging_type: string; packages: number | null; lots: number; volume_m3: string }[] } | null;
}

/** The weight a site holds against the weight it may hold: every lot once, whatever its zone. */
/** The weight on a site, every lot once. A limit on it is a stock limit on the whole site. */
export interface SiteLoad {
  quantity_kg: string;
  lots: number;
  unweighed_lots: number;
}

export interface Zone {
  ulid: string;
  code: string;
  name: string;
  zone_type: string | null;
  capacity_kg: string | null;
  capacity_m3: string | null;
  /** How the room is measured: packages per packaging (sharing one room) or volume against `capacity_m3`. */
  space_method: 'packaging' | 'volume';
  /** A volume is on record but the room is measured in packages: kept, not used, to be reviewed. */
  inactive_volume?: boolean;
  capacity_alert_pct: number;
  is_waste_storage: boolean;
  is_active: boolean;
  /** "This zone holds 40 bales, or 100 bags". */
  capacities: { packaging_type: string; max_count: number }[];
  /** Empty = the zone accepts anything. */
  accepted_waste_types: string[];
  accepted_colors: string[];
  fill: ZoneFill;
}

export interface Site {
  ulid: string;
  code: string;
  name: string;
  site_kind: 'production' | 'warehouse' | 'mixed';
  address_line1: string | null;
  city: string | null;
  postal_code: string | null;
  region: string | null;
  timezone: string | null;
  regulatory_identifier: string | null;
  load?: SiteLoad;
  /** Zones of the site with a volume on record that their room does not use. */
  inactive_volume_zones?: number;
  is_active: boolean;
  zones_count?: number;
  zones?: Zone[];
}

export interface WasteType {
  ulid: string;
  code: string;
  name: string;
  description: string | null;
  catalog_item: string | null;
  waste_family: string | null;
  regulatory_code: string | null;
  is_hazardous: boolean;
  /** A hazardous type created before its code was required: its lots wait until the code is completed. */
  regulatory_code_missing?: boolean;
  /** This waste only leaves the site under an authorisation (declaration signed by customs). */
  requires_authorization: boolean;
  unit: string | null;
  /** What a lot of this type is declared and compared in: a weight, a count of pieces or a volume. */
  measure_dimension?: MeasureDimension;
  measurement_method?: 'weighed' | 'counted' | 'measured' | 'estimated';
  packaging_type: string | null;
  color_family: string | null;
  treatment_channel: string | null;
  default_grammage_gsm: string | null;
  default_composition: { material: string; pct: string }[] | null;
  density_kg_m3: string | null;
  unit_weight_kg: string | null;
  is_active: boolean;
}

export type MeasureDimension = 'mass' | 'count' | 'volume';

/** Outcome of comparing what was measured with what was expected. `no_reference`: nothing reliable to compare with. */
export type ToleranceStatus = 'within' | 'warning' | 'blocking' | 'no_reference' | 'not_measured';

/** The rule that applies to a waste type handled in a given way, and where it comes from. */
export interface ToleranceRuleSnapshot {
  source: 'type_channel' | 'type' | 'channel' | 'company' | 'company_setting' | 'default';
  rule: string | null;
  warning_pct: string | null;
  blocking_pct: string | null;
  direction: 'both' | 'excess' | 'shortage';
  basis: 'operational' | 'legal';
  reference: string | null;
  channel: string | null;
}

/** A rule as applied to one reception: the figures it was applied to are kept with it. */
export interface ToleranceDecision extends ToleranceRuleSnapshot {
  unit: string;
  /** 'estimated': what left was a guess, not a measure — the gap is an indication and the tolerance is not said to be met. */
  reference_basis?: 'measured' | 'estimated';
  reference_quantity: string | null;
  measured_quantity: string | null;
  /** Signed: + = more than what left. */
  difference: string | null;
  pct: string | null;
  pct_abs: string | null;
}

export interface ToleranceRule {
  ulid: string;
  waste_type: { ulid: string; code: string; name: string; unit: string | null } | null;
  treatment_channel: string | null;
  warning_pct: string | null;
  blocking_pct: string | null;
  direction: 'both' | 'excess' | 'shortage';
  basis: 'operational' | 'legal';
  reference: string | null;
  notes: string | null;
  is_active: boolean;
}

export type LotStatus = 'created' | 'stored' | 'awaiting_pickup' | 'collected' | 'treated' | 'closed';

/** Where a waste lot comes from in production; each part may be unknown. */
export interface LotOrigin {
  production_order: { ulid: string; order_number: string } | null;
  article: { reference: string; name: string } | null;
  customer_order: string | null;
  client: string | null;
  step: { code: string; name: Localized } | null;
  raw_material: { ulid: string; reference: string; name: string } | null;
  supplier: string | null;
  batch: { ulid: string; batch_number: string } | null;
}

/** A manufacturing order a lot can be attached to: only what is needed to choose it. */
export interface OpenOrder {
  ulid: string;
  order_number: string;
  article: { reference: string; name: string };
  steps: { step: string; site: string }[];
  materials: { ulid: string; reference: string; name: string }[];
}

export interface Named {
  ulid: string;
  code: string;
  name: string;
}

/** The family of causes of a scrap reason: the 6 M of a cause-and-effect diagram. */
export type ScrapCategory = 'material' | 'machine' | 'method' | 'manpower' | 'measurement' | 'environment';
export const SCRAP_CATEGORIES: ScrapCategory[] = ['material', 'machine', 'method', 'manpower', 'measurement', 'environment'];

/** A scrap reason as a lot names it. */
export interface ScrapReasonRef {
  ulid: string;
  code: string;
  label: string;
  category: ScrapCategory | null;
  /** #RRGGBB, or null for the default tint. */
  color: string | null;
}

/** A scrap reason of the company's list, with what its lots weigh (inside the sites the user may read). */
export interface ScrapReason extends ScrapReasonRef {
  description: string | null;
  sort_order: number;
  is_active: boolean;
  lots: number;
  weight_kg: string;
  /** For who may see production costs, when all its lots share one currency. */
  material_value: { amount: string; currency: string } | null;
}

export interface LotMaterialCost {
  /** Per unit of the lot's material quantity (else of the material): the typed price, or the batch's. */
  unit_cost: string | null;
  unit: string | null;
  /** The price typed on the lot; null when the batches price it. */
  unit_price: string | null;
  per_kg: string | null;
  value: string | null;
  currency: string | null;
  /** entered: typed on the lot; lot: its own batch; consumption: the batch its OF consumed; latest: last batch received by its date. */
  basis: 'entered' | 'lot' | 'consumption' | 'latest' | null;
  batch: { ulid: string; batch_number: string; received_on: string | null } | null;
}

export interface Lot {
  ulid: string;
  lot_number: string;
  status: LotStatus;
  closed_reason: string | null;
  /** Made into articles on site: the upcycling order that used it. */
  upcycled?: { order: string; order_number: string; used_on: string; weight_kg: string } | null;
  origin_type: 'created' | 'split' | 'grouping';
  site: Named | null;
  zone: Named | null;
  waste_type: Named | null;
  is_hazardous: boolean;
  regulatory_code: string | null;
  packaging_type: string | null;
  /** How many packages (bags, bales…) the lot is made of; null for loose waste, which has none. */
  package_count?: number | null;
  /** false = the default of one, or a figure nobody checked. */
  package_count_confirmed?: boolean;
  /** null = nobody weighed the lot yet. Never to be read as 0 kg. */
  net_weight_kg: string | null;
  /** Where the weight comes from: a scale, the quantity × the conversion of the type, a guess of the person, or nothing yet. */
  weight_basis?: 'measured' | 'computed' | 'estimated' | 'unknown';
  gross_weight_kg: string | null;
  tare_weight_kg: string | null;
  quantity?: string | null;
  unit?: string | null;
  color_family: string | null;
  color_label: string | null;
  /** null when the lot says nothing about its origin. */
  origin?: LotOrigin | null;
  grammage_gsm: string | null;
  composition_label: string | null;
  /** Where the composition comes from: typed by a person, copied from a raw material, the defaults of the waste type
   * (to be checked), averaged from grouped lots, kept from the lot split; null = not known. */
  composition_source?: CompositionSource | null;
  notes: string | null;
  /** Why the material was scrapped: a reason of the company's list (UE24 "Trous dans le tissu"), and the lot's own note. */
  scrap_reason?: ScrapReasonRef | null;
  scrap_note?: string | null;
  /** What its material cost, priced by a batch of the raw material; null for people who may not see production costs. */
  material_cost?: LotMaterialCost | null;
  /** How much of its raw material the lot is, in which unit of it (m, kg, piece). */
  material_quantity?: { quantity: string; unit: string | null } | null;
  qr: string | null;
  label_print_count: number;
  version: number;
  generated_at: string;
  stored_at: string | null;
  awaiting_pickup_at: string | null;
  collected_at: string | null;
  treated_at: string | null;
  closed_at: string | null;
}

export interface LotDetailMeta {
  composition: { material: string; name: Localized; pct: string }[];
  /** The listing of the bourse the lot is offered in (draft or published); null otherwise. */
  listing?: { ulid: string; listing_number: string; status: string } | null;
  parents: { ulid: string; lot_number: string; status: LotStatus; relation_type: string; quantity_kg: string }[];
  children: { ulid: string; lot_number: string; status: LotStatus; relation_type: string; quantity_kg: string }[];
  pickup: { ulid: string; pickup_number: string; status: PickupStatus; provider: string; line_status: string; received_weight_kg: string | null } | null;
}

export interface LotEvent {
  event_type: string;
  from_status: LotStatus | null;
  to_status: LotStatus | null;
  weight_kg: string | null;
  payload: Record<string, unknown> | null;
  source: string;
  occurred_at: string;
  actor: string | null;
  from_zone: string | null;
  to_zone: string | null;
  pickup_number: string | null;
}

export interface StockRow {
  site: string;
  site_name: string;
  zone: string;
  zone_name: string;
  waste_type: string;
  waste_type_name: string;
  is_hazardous: boolean;
  unit: string | null;
  quantity_in_unit: string | null;
  quantity_kg: string;
  awaiting_pickup_kg: string;
  lots: number;
  /** Lots of the line nobody weighed: in `lots`, not in `quantity_kg`. */
  unweighed_lots?: number;
  oldest_lot_at: string;
  zone_quantity_kg: string;
  zone_capacity_kg: string | null;
  zone_alert_level: 'warning' | 'exceeded' | null;
  zone_fill: ZoneFill;
}

export interface StockResponse {
  data: StockRow[];
  /** Each limit with what it measures, in its own unit. `quantity_kg` and `max_quantity_kg` only exist for a limit that is a weight. */
  thresholds: { ulid: string; unit: StockLimitUnit; packaging_type: string | null; quantity: string; max_quantity: string; quantity_kg: string | null; unweighed_lots?: number; max_quantity_kg: string | null; alert_level: 'warning' | 'exceeded' | 'unverifiable' | null; constraint: LimitResult }[];
  /** Each site of the rows with the weight it holds against its capacity. */
  sites: ({ site: string; site_name: string } & SiteLoad)[];
  meta: { total_kg: string; unweighed_lots?: number; generated_at: string };
}

/** What a stock limit or a minimum is stated in: a weight, pieces, a volume, or packages of one packaging. */
export type StockLimitUnit = 'kg' | 't' | 'piece' | 'l' | 'm3' | 'package';

export interface StockThreshold {
  ulid: string;
  site: string;
  site_name: string;
  zone: string | null;
  zone_name: string | null;
  waste_type: string | null;
  waste_type_name: string | null;
  /** The limit in its own unit; `packaging_type` says which packages a limit in packages counts. */
  max_quantity: string;
  unit: StockLimitUnit;
  packaging_type: string | null;
  max_quantity_kg: string | null;
  warning_pct: number;
  alert_level: 'warning' | 'exceeded' | 'unverifiable' | null;
  alerted_at: string | null;
  is_active: boolean;
}

export type PickupStatus = 'draft' | 'requested' | 'confirmed' | 'refused' | 'collected' | 'received' | 'completed' | 'cancelled';

export type CompositionSource = 'entered' | 'raw_material' | 'waste_type' | 'grouping' | 'split';

export interface MarketplaceDealSummary {
  negotiation: string;
  listing: string;
  listing_number: string;
  pricing_mode: 'per_kg' | 'per_tonne' | 'flat';
  unit_price: string;
  direction: 'revenue' | 'cost';
  currency_code: string;
  pickup_date: string | null;
  commission_pct: string | null;
  accepted_at: string | null;
}

export interface PickupLine {
  /** Lot identifier; only present for the industrial that owns the pickup. */
  lot: string | null;
  lot_number_snapshot: string;
  qr_tag_value_snapshot: string | null;
  waste_type_label_snapshot: string;
  /** What the lot is made of, as it was put on the pickup; null when not known. */
  composition?: { material: string; pct: string }[] | null;
  regulatory_code_snapshot: string | null;
  is_hazardous: boolean;
  line_status: 'planned' | 'loaded' | 'not_loaded' | 'received' | 'rejected' | 'treated';
  declared_weight_kg: string | null;
  /** 'estimated': the weight the lot left with is a guess; a price per kilogram cannot be based on it. */
  weight_basis?: 'measured' | 'computed' | 'estimated' | 'unknown' | null;
  departure_weight_kg: string | null;
  received_weight_kg: string | null;
  weight_variance_pct: string | null;
  variance_flagged: boolean;
  /** What the line is compared in, its unit, and its quantities in that unit (null for weighed waste). */
  measure_dimension?: MeasureDimension;
  unit?: string;
  declared_quantity?: string | null;
  departure_quantity?: string | null;
  received_quantity?: string | null;
  /** How the lot is packed and with how many packages it was requested and loaded; a count corrected after departure stands beside it. */
  packaging_type?: string | null;
  package_count?: number | null;
  corrected_package_count?: number | null;
  planned_channel?: string | null;
  tolerance_status?: ToleranceStatus | null;
  tolerance?: ToleranceDecision | null;
  treatment_channel: string | null;
  pricing_mode: 'per_kg' | 'per_tonne' | 'flat' | null;
  unit_price: string | null;
  net_amount: string | null;
}

export interface Pickup {
  ulid: string;
  pickup_number: string;
  status: PickupStatus;
  company: { ulid: string; legal_name: string } | null;
  /** The receiver. `external`: a partner without an account — the industrial records each stage itself. */
  provider: { ulid: string; legal_name: string; external?: boolean } | null;
  /** The transporter when it is not the receiver. */
  transporter: { ulid: string; legal_name: string; external?: boolean } | null;
  site: { ulid: string; code: string; name: string; address_line1: string | null; city: string | null } | null;
  requested_date: string;
  confirmed_date: string | null;
  collected_at: string | null;
  received_at: string | null;
  /** Who a request waits for: the receiver (it sets the date), then a transporter of the platform other than the receiver. */
  awaiting?: 'receiver' | 'transporter' | null;
  /** Whether a transporter of the platform, other than the receiver, confirms the date too. */
  transporter_confirms?: boolean;
  transporter_confirmed_at?: string | null;
  /** What the provider reading the pickup is on it; empty for the owner. */
  viewer_roles?: ('receiver' | 'transporter')[];
  /** Whose refusal it was. */
  refused_by?: 'receiver' | 'transporter' | null;
  refusal_reason: string | null;
  cancellation_reason: string | null;
  /** What the receiver asked of this collection when it was requested, and the answer; null when it asked for nothing. */
  provider_requirements?: ProviderRequirements | null;
  /** The same requirements judged again on what was loaded, beside the first answer; null before loading or when nothing is asked. */
  loading_requirements?: LoadingRequirements | null;
  /** Where the documents stand, apart from the status: a closed pickup may still wait for signatures. */
  compliance?: PickupCompliance;
  compliance_state?: PickupComplianceState | null;
  departure_weight_kg: string | null;
  received_weight_kg: string | null;
  weight_variance_kg: string | null;
  weight_variance_pct: string | null;
  variance_flagged: boolean;
  /** The worst outcome among the lots. */
  tolerance_status?: ToleranceStatus | null;
  variance_acknowledged: boolean;
  /** 'authorized': a gap above the blocking limit, accepted by someone entitled to. */
  variance_decision?: 'acknowledged' | 'authorized' | null;
  variance_comment: string | null;
  currency_code: string;
  /** The deal of the bourse this pickup carries out: its agreed price is applied at reception. */
  marketplace_deal?: MarketplaceDealSummary | null;
  /** The contracts of the receiver and of the transporter this pickup falls under. */
  contract?: { ulid: string; contract_number: string; title: string } | null;
  transport_contract?: { ulid: string; contract_number: string; title: string } | null;
  /** Their fees for this pickup, signed for the company (negative = it pays); written at reception. */
  contract_fees_amount?: string | null;
  lots_count?: number;
  /** Lots of the pickup whose weight is not known: its weights are the sum of the others. */
  unweighed_lots?: number;
  /** The same per stage: lots that left without a weight, lots received without one. The totals leave them out. */
  departure_unweighed_lots?: number;
  received_unweighed_lots?: number;
  declared_weight_kg?: string;
  net_amount?: string | null;
  lots?: PickupLine[];
}

export interface ProviderAccreditation {
  ulid: string;
  type: string;
  name: Localized;
  covers_hazardous: boolean;
  reference_number: string;
  valid_from: string;
  expires_on: string;
  days_left?: number;
  state?: 'valid' | 'expiring' | 'expired';
  issuing_authority?: string | null;
  review_status?: 'pending' | 'approved' | 'rejected' | 'revoked';
  rejection_reason?: string | null;
  expired?: boolean;
}

export interface DirectoryProvider {
  ulid: string;
  legal_name: string;
  city: string | null;
  roles: string[];
  description: string | null;
  service_area: string | null;
  contact: { name: string | null; email: string | null; phone: string | null };
  channels: string[];
  accepted_wastes: AcceptedWasteRule[];
  accreditations: ProviderAccreditation[];
  accepts_hazardous: boolean;
  partnership: { ulid: string; status: string } | null;
  selectable: boolean;
  blocked_reason: 'no_valid_accreditation' | 'not_a_partner' | null;
}

/** A transporter or a receiver without an account on the platform, recorded by the company for its own use. */
export interface ExternalPartner {
  ulid: string;
  legal_name: string;
  tax_id: string | null;
  address_line1: string | null;
  postal_code: string | null;
  city: string | null;
  phone: string | null;
  email: string | null;
  contact_name: string | null;
  roles: ('collector' | 'transporter' | 'recycler' | 'sorter')[];
  accreditation_reference: string | null;
  accreditation_expires_on: string | null;
  covers_hazardous: boolean;
  notes: string | null;
  is_active: boolean;
  /** The account the partner opened later; new pickups then go through the platform. */
  linked_company: { ulid: string; legal_name: string } | null;
  /** A provider of the platform with the same tax ID: probably this partner. */
  suggested_company: { ulid: string; legal_name: string } | null;
  /** What the partner asks of a collection, as the company wrote it down: never confirmed by the partner. */
  requirements?: PartnerRequirement[];
  /** Lines nobody has looked at since the partner opened an account. */
  requirements_to_review?: number;
  /** What the provider publishes itself, once the partner has an account: shown beside the company's notes. */
  provider_requirements?: RequirementRule[];
}

/** What is asked of a collection of one waste for one treatment: a minimum in a unit, a packaging, and whether falling short refuses. */
export interface RequirementRule {
  family: string | null;
  /** One of the company's own waste types, for what the company writes down about a partner. */
  waste_type?: { ulid: string; code: string; name: string } | null;
  /** An item of the shared catalogue, for what a provider publishes. */
  catalog_item?: string | null;
  /** A line of one type that also counts its lots in the family's line, instead of replacing it for them. */
  adds_to_family?: boolean;
  channel: string;
  min_quantity: string | null;
  min_unit: StockLimitUnit | null;
  min_packaging_type: string | null;
  required_packaging_type: string | null;
  is_blocking: boolean;
  notes: string | null;
}

export interface PartnerRequirement extends RequirementRule {
  ulid: string;
  /** Where the company read it: a contract, an email. */
  contract_reference: string | null;
  needs_review: boolean;
  reviewed_at: string | null;
  updated_at: string | null;
  updated_by: string | null;
}

/** How much of an authorisation the pickups have used; counted from them, never stored. */
export interface AuthorizationUsage {
  /** Every limit the document states, each with its own answer. */
  constraints: LimitResult[];
  outcome: LimitResult['outcome'] | null;
  /** A limit is exceeded or cannot be verified: nothing more can be drawn. */
  blocked: boolean;
  failing: string[];
  used: { kg: string; lots: number; counts: Record<string, number> };
}

/** Authorisation to have a waste type leave the site: a period and an allowed quantity. */
export interface WasteAuthorization {
  ulid: string;
  reference: string;
  waste_type: { ulid: string; name: string };
  issued_on: string | null;
  valid_from: string;
  valid_until: string;
  max_kg: string | null;
  max_lots: number | null;
  /** false: each packaging has its own limit. true: the document states one quantity its packagings share. */
  shared_packaging_allowance: boolean;
  limits: { packaging_type: string; max_count: number }[];
  alert_pct: number;
  notes: string | null;
  is_active: boolean;
  has_file: boolean;
  state: 'upcoming' | 'valid' | 'ended' | 'withdrawn';
  /** Pickups draw on it: its waste type, period and quantities can no longer change. */
  in_use: boolean;
  usage: AuthorizationUsage;
}

/** Whether a selection of lots would be covered on a date. `reason` null = covered. */
export interface AuthorizationCheck {
  waste_type: string;
  reference: string | null;
  valid_until: string | null;
  /** 'unverifiable': the authorisation is limited in weight and the lots listed in `unweighed` have no measured weight. */
  reason: 'missing' | 'exceeded' | 'packaging' | 'unverifiable' | null;
  unweighed?: string[];
  /** For 'packaging': the lots a document stated in packages cannot count (loose, or a packaging it does not name). */
  uncounted?: string[];
  /** Every limit of the document with this selection added, and as it stands without it. */
  constraints: LimitResult[];
  before: LimitResult[];
}

export interface Dashboard {
  period: { from: string; to: string };
  totals: {
    generated_kg: string;
    generated_lots: number;
    /** Lots nobody weighed: counted as lots, in none of the weights. */
    unweighed_lots?: number;
    hazardous_kg: string;
    evacuated_kg: string;
    recovered_kg: string;
    landfill_kg: string;
    undeclared_channel_kg: string;
    recovery_rate_pct: string | null;
    landfill_share_pct: string | null;
    pieces_produced: number;
    kg_per_piece: string | null;
    revenue: string;
    cost: string;
    net_balance: string;
  };
  by_month: { month: string; generated_kg: string; evacuated_kg: string; net_balance: string }[];
  by_waste_type: { waste_type: string; name: string; is_hazardous: boolean; kg: string; lots: number }[];
  by_site: { site: string; name: string; kg: string; lots: number }[];
  by_channel: { channel: string | null; is_valorization: boolean; is_landfill: boolean; kg: string }[];
}

export interface RegisterRow {
  lot: string;
  generated_at: string;
  lot_number: string;
  site: string;
  zone: string;
  waste_type: string;
  regulatory_code: string | null;
  is_hazardous: boolean;
  net_weight_kg: string;
  origin_type: string;
  status: LotStatus;
  pickup_number: string | null;
  collected_at: string | null;
  provider: string | null;
  received_weight_kg: string | null;
  channel: string | null;
}

export interface DocumentRecord {
  ulid: string;
  document_type: 'recycling_certificate' | 'destruction_certificate' | 'hazardous_manifest' | 'annual_declaration';
  title: string;
  reference_number: string | null;
  status: string;
  site: { ulid: string; code: string; name: string } | null;
  pickup: { ulid: string; pickup_number: string } | null;
  uploaded_by: { ulid: string; legal_name: string } | null;
  has_file: boolean;
  issued_at: string | null;
  retention_until: string | null;
  created_at: string;
}

export interface Manifest {
  ulid: string;
  manifest_number: string;
  /** `pending_signed_copy`: everyone has signed, at least one by hand; the scan of the signed slip is still to attach. */
  status: 'draft' | 'pending_producer_signature' | 'pending_transporter_signature' | 'pending_receiver_signature' | 'pending_signed_copy' | 'completed' | 'cancelled';
  pickup: { ulid: string; pickup_number: string } | null;
  /** The archived document of a completed slip (the signed copy, or the signed PDF). */
  document?: { ulid: string } | null;
  regulatory_code: string | null;
  is_hazardous: boolean;
  waste_type: string | null;
  package_count: number | null;
  declared_weight_kg: string | null;
  received_weight_kg: string | null;
  producer: Record<string, string | null>;
  transporter: Record<string, string | null>;
  receiver: Record<string, string | null>;
  signatures: {
    party: 'producer' | 'transporter' | 'receiver';
    sequence: number;
    status: string;
    company: { ulid: string | null; legal_name: string | null };
    /** A partner without an account: it can only sign by hand. */
    external: boolean;
    method: 'electronic' | 'paper' | null;
    signed_by: string | null;
    /** For a handwritten signature: the user who typed it in. */
    recorded_by: string | null;
    signed_at: string | null;
  }[];
  /** The company expected to act next: the signer, or the owner of the slip for a partner without an account. */
  awaiting_company: string | null;
  awaiting_party: 'producer' | 'transporter' | 'receiver' | null;
  awaiting_external: boolean;
  created_at: string;
}

export interface Declaration {
  ulid: string;
  site: { ulid: string; code: string; name: string } | null;
  format_code: string;
  reporting_year: number;
  status: 'draft' | 'in_review' | 'validated' | 'submitted';
  figures: {
    produced: { regulatory_code: string | null; waste_type: string; is_hazardous: boolean; kg: string; lots: number }[];
    evacuated: { regulatory_code: string | null; waste_type: string; is_hazardous: boolean; kg: string; provider: string; channel: string | null }[];
    totals: { produced_kg: string; hazardous_produced_kg: string; evacuated_kg: string; stock_at_year_end_kg: string };
  };
  computed_at: string | null;
  validated_at: string | null;
  submission_reference: string | null;
  document: string | null;
}

export interface GeneratedReport {
  ulid: string;
  report_type: 'waste_register' | 'rse_summary' | 'economic_balance';
  format: 'pdf' | 'xlsx';
  status: 'queued' | 'processing' | 'completed' | 'failed' | 'expired';
  parameters: { from?: string; to?: string; site?: string | null; lang?: string };
  downloadable: boolean;
  error_message: string | null;
  created_at: string;
  expires_at: string | null;
}

export interface AppNotification {
  id: string;
  type: string;
  params: Record<string, string | number | null>;
  link: string | null;
  read_at: string | null;
  created_at: string;
}

export interface Member {
  ulid: string;
  first_name: string;
  last_name: string;
  email: string;
  phone: string | null;
  job_title: string | null;
  status: 'active' | 'suspended';
  two_factor_enabled: boolean;
  joined_at: string;
  last_login_at: string | null;
  assignments: { role: string; label: Localized | null; site: string | null; site_name: string | null }[];
}

export interface Invitation {
  ulid: string;
  email: string;
  first_name: string | null;
  last_name: string | null;
  role: string;
  sites: string[];
  status: 'pending' | 'accepted' | 'expired' | 'revoked';
  expires_at: string;
  last_sent_at: string;
  send_count: number;
}

export interface RoleDefinition {
  name: string;
  label: Localized | null;
  is_system?: boolean;
  audience?: string;
  permissions: string[];
}

export interface AuditEntry {
  event: string;
  entity: string;
  object: string | null;
  actor_type: string;
  actor: { ulid: string; name: string } | null;
  source: string;
  old_values: Record<string, unknown> | null;
  new_values: Record<string, unknown> | null;
  ip_address: string | null;
  request_id: string | null;
  occurred_at: string;
}

export interface Invoice {
  ulid: string;
  invoice_number: string;
  status: 'issued' | 'partially_paid' | 'paid' | 'overdue' | 'cancelled';
  issue_date: string;
  due_date: string | null;
  period_start: string | null;
  period_end: string | null;
  currency_code: string;
  subtotal_amount: string;
  tax_amount: string;
  stamp_duty_amount: string;
  total_amount: string;
  amount_paid: string;
  pending_payment: boolean;
}

export interface Subscription {
  current: {
    plan: string | null;
    status: 'trialing' | 'active' | 'past_due' | 'suspended' | 'cancelled' | 'expired';
    billing_interval: string;
    sites_quantity: number;
    unit_amount: string | null;
    currency_code: string;
    trial_ends_at: string | null;
    current_period_start: string | null;
    current_period_end: string | null;
    cancel_at_period_end: boolean;
  } | null;
  active_sites: number;
  requested_plan: string | null;
  requested_sites: number | null;
  plans: { code: string; name: Localized; billing_model: string; is_trial: boolean }[];
}

/** A colour offered on lots and waste types: a default of the platform, or one the company added. */
export interface Color {
  code: string;
  name: Localized;
  /** "custom", or the colour library the colour refers to ("pantone"). */
  color_system: string;
  /** Inside a library: coated, uncoated, metallic… */
  collection: string | null;
  /** The reference as the library writes it, or the company's own code for a custom colour. */
  reference_code: string | null;
  hex_color: string | null;
  rgb: { r: number; g: number; b: number } | null;
  /** Computed from the screen colour, not measured on a sample. */
  lab: { l: number; a: number; b: number } | null;
  /** Typed by the company, e.g. "19-4052 TCX", or the reference of the catalogue colour it was taken from. */
  pantone_reference: string | null;
  source: 'platform' | 'import' | 'user';
  verification_status: string;
  /** Belongs to the company (added by hand or taken from the catalogue). */
  is_custom: boolean;
  /** A row of the reference catalogue: read, never modified. */
  is_catalogue: boolean;
  is_active: boolean;
}

/** A catalogue colour, with the code of the company colour taken from it, if any. */
export interface CatalogueColor extends Color {
  taken_as: string | null;
}

/** A catalogue colour near a given one; `delta_e` is the CIEDE2000 distance (0 = identical). */
export interface ColorMatch extends Color {
  delta_e: number;
}

export interface Reference {
  zone_types: { code: string; name: Localized; is_waste_storage: boolean }[];
  packaging_types: { code: string; name: Localized }[];
  units: { code: string; name: Localized; symbol: string }[];
  /** How a raw material is counted: metres, kilograms or pieces. */
  material_units: { code: string; name: Localized; symbol: string }[];
  waste_families: { code: string; name: Localized }[];
  /** Shared names of waste types, each in its family: what a provider names for a requirement of one type. */
  waste_catalog_items?: { code: string; name: Localized; waste_family: string }[];
  materials: { code: string; name: Localized }[];
  color_families: { code: string; name: Localized; hex_color: string | null; pantone_reference: string | null; color_system: string; collection: string | null }[];
  treatment_channels: { code: string; name: Localized; is_valorization: boolean; is_landfill: boolean }[];
  regulatory_waste_codes: { code: string; label: Localized; is_hazardous: boolean }[];
}

export interface OnboardingState {
  completed: boolean;
  dismissed: boolean;
  steps: { key: 'profile' | 'sites' | 'waste_types' | 'users' | 'providers'; done: boolean; skipped: boolean; count: number }[];
}

/** What a provider accepts and what it asks of a collection of it: a minimum in a unit, a packaging, and whether falling short refuses the request. */
export interface AcceptedWasteRule {
  channel: string;
  family: string | null;
  catalog_item: string | null;
  min_quantity: string | null;
  min_unit: StockLimitUnit | null;
  /** The packaging a minimum in packages counts. */
  min_packaging_type: string | null;
  /** The packaging the provider asks this waste to arrive in. */
  required_packaging_type: string | null;
  is_blocking: boolean;
  /** A line of one catalogue item that also counts its lots in the family's line. */
  adds_to_family?: boolean;
  min_quantity_kg: string | null;
  notes: string | null;
}

/** The requirements of a provider judged on a collection: each on its own, and whether the request may go out. */
export interface ProviderRequirements {
  constraints: LimitResult[];
  outcome: LimitResult['outcome'] | null;
  /** A blocking requirement is not met or cannot be verified. */
  blocked: boolean;
  failing: string[];
  /** Before the request: whether this person may send it all the same, with a reason. */
  may_override?: boolean;
  decided_at?: string;
  /** Sent although a blocking requirement failed: who decided it, and why. */
  override?: { reason: string; by: string; at: string } | null;
}

/** What the receiver asks, judged again on what left. Nothing is refused then; a blocking requirement no longer met is an exception someone explains. */
export interface LoadingRequirements {
  evaluated_at: string;
  constraints: LimitResult[];
  outcome: LimitResult['outcome'] | null;
  /** Requirements not met, or not verifiable, on what left. */
  unmet: string[];
  /** Among them, the blocking ones. */
  failing: string[];
  /** Lots of the request that stayed on site. */
  left_behind: string[];
  exception: { failing: string[]; acknowledged: { reason: string; by: string; at: string } | null } | null;
}

/** not_due: nothing has left yet · incomplete: a lot that left has no slip · pending: a signature or a signed copy is missing · complete. */
export type PickupComplianceState = 'not_applicable' | 'not_due' | 'incomplete' | 'pending' | 'complete';

export interface PickupCompliance {
  state: PickupComplianceState;
  slips: number;
  slips_completed: number;
  pending_slips: { ulid: string; number: string; waiting_for: 'producer' | 'transporter' | 'receiver' | 'signed_copy' }[];
  /** Hazardous lots no slip can carry: their waste type has no regulatory code yet. */
  missing_codes: { waste_type: string; code: string; name: string; lots: string[] }[];
  /** Lots that left and are on no slip yet for another reason. */
  lots_without_slip: string[];
}

/** An entry of the lists of authorised waste operators published by ANGed (the agency's word, not checked here). */
export interface RegistryOperator {
  ulid: string;
  registry: string;
  list: string;
  list_title: string;
  hazardous: boolean;
  legal_name: string;
  contact_name: string | null;
  phone: string | null;
  fax: string | null;
  email: string | null;
  head_office: string | null;
  plant_address: string | null;
  governorate: string | null;
  activity: string | null;
  waste: string | null;
  roles: ('collector' | 'transporter' | 'recycler' | 'sorter' | 'storer')[];
  authorization_number: string | null;
  valid_from: string | null;
  valid_until: string | null;
  expired: boolean;
  annual_tonnage: string | null;
  collection_area: string | null;
  withdrawal: string | null;
  source_url: string | null;
  extracted_on: string | null;
}

export interface RegistryLists {
  lists: { code: string; title: string; hazardous: boolean; entries: number }[];
  governorates: string[];
  extracted_on: string | null;
  total: number;
}
