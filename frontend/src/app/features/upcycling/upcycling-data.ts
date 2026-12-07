import { ConsumedMaterial, ManufacturingOrder, OfExpense, OfFinance, OfStatus, PartyRef, ProducedLot } from '../production/production-data';

/** A waste type an upcycled article takes, and how much of it one piece takes. */
export interface ArticleInput {
  waste_type: string;
  code: string;
  name: string;
  kg_per_piece: string;
}

/** An article made out of waste: what one piece takes of each waste type, and the other materials it needs. */
export interface UpcycledArticle {
  ulid: string;
  reference: string;
  name: string;
  family: string | null;
  client: PartyRef | null;
  notes: string | null;
  is_active: boolean;
  inputs: ArticleInput[];
  waste_kg_per_piece: string;
  materials: { material: string; reference: string; name: string; unit: string; quantity_per_piece: string }[];
  orders: number;
}

/** A lot of waste an order used: where it came from, what it weighed and was worth. */
export interface UsedLot {
  lot: string;
  lot_number: string;
  weight_kg: string;
  used_on: string;
  waste_type: { ulid: string; code: string; name: string };
  site: string;
  material: { reference: string; name: string } | null;
  scrap_reason: { code: string; label: string } | null;
  source_order: { ulid: string; order_number: string } | null;
  composition: { material: string; pct: string }[];
  material_value: string | null;
  currency: string | null;
}

/** An order that makes upcycled articles out of waste lots (an OF of the kind "upcycling"). */
export interface UpcyclingOrder {
  ulid: string;
  order_number: string;
  status: OfStatus;
  article: { ulid: string; reference: string; name: string } | null;
  client: PartyRef | null;
  customer_order: { ulid: string; order_number: string } | null;
  quantity_planned: number;
  quantity_produced: number | null;
  started_on: string | null;
  finished_on: string | null;
  notes: string | null;
  lots_used: number;
  used_kg: string;
  needed_kg: string | null;
  needs?: { waste_type: string; code: string; name: string; kg_per_piece: string | null; needed_kg: string | null; used_kg: string }[];
  lots?: UsedLot[];
  composition?: { lines: { material: string; pct: string }[]; label: string | null; known_kg: string };
  recycled_content?: { waste_kg: string; other_kg: string; pct: number | null; unknown_materials: boolean };
  waste_kg_per_piece?: string | null;
  materials?: ConsumedMaterial[];
  consumptions?: ManufacturingOrder['consumptions'];
  produced_lots?: ProducedLot[];
  produced?: OfFinance['produced'];
  expenses?: OfExpense[];
  finance?: (OfFinance & { waste: { value: string; unvalued_lots: number; other_currency_lots: number; total_cost: string; gain: string | null; margin_pct: number | null } }) | null;
}

/** A lot the order can use. */
export interface AvailableLot {
  ulid: string;
  lot_number: string;
  net_weight_kg: string;
  generated_at: string | null;
  status: string;
  site: { ulid: string; name: string };
  zone: { ulid: string; code: string; name: string };
  waste_type: { ulid: string; code: string; name: string };
  composition: { material: string; pct: string }[];
  matches_recipe: boolean;
}

/** The module's figures over a period. Money is null for who may not see it. */
export interface UpcyclingStats {
  period: { from: string; to: string };
  currency: string;
  totals: {
    upcycled_kg: string;
    lots_used: number;
    orders: number;
    pieces_produced: number;
    material_value: string | null;
    avoided_disposal_cost: string | null;
    avoided_disposal_kg: string;
    produced_value: string | null;
  };
  by_waste_type: { waste_type: string; code: string; name: string; kg: string; lots: number; disposal_cost_per_kg: string | null }[];
  by_month: { month: string; kg: string }[];
  by_article: { article: string; reference: string; name: string; pieces: number }[];
}

/** The order as the production dialogs (pieces made, expenses, materials) read it. */
export const asProduction = (order: UpcyclingOrder): ManufacturingOrder =>
  ({ ...order, article: order.article ?? { ulid: '', reference: '', name: '' }, size_grid: null, sizes: [], steps: [] }) as unknown as ManufacturingOrder;

/** The sheet the company wrote for a product of its catalogue. */
export interface CatalogueSheet {
  is_published: boolean;
  title: string | null;
  description: string | null;
  price: string | null;
  currency: string | null;
  min_quantity: number | null;
  lead_time_days: number | null;
}

/** An upcycled article in the catalogue: its sheet (none written yet: null) and what DivaWaste knows of it. */
export interface CatalogueProduct {
  article: { ulid: string; reference: string; name: string; is_active: boolean };
  sheet: CatalogueSheet | null;
  title: string;
  photos: { ulid: string }[];
  in_stock: number;
  waste_types: (string | Record<string, string>)[];
  waste_kg_per_piece: string;
  recycled_content_pct: number | null;
  composition: string | null;
  upcycled_kg: string;
}

/** The catalogue as the company manages it. */
export interface Catalogue {
  is_public: boolean;
  token: string;
  title: string | null;
  intro: string | null;
  contact_email: string | null;
  contact_phone: string | null;
  new_requests: number;
  products?: CatalogueProduct[];
}

export type CatalogueRequestStatus = 'new' | 'answered' | 'converted' | 'declined';

/** What a buyer asked from the public catalogue. */
export interface CatalogueRequest {
  ulid: string;
  status: CatalogueRequestStatus;
  article: { ulid: string; reference: string; name: string } | null;
  buyer_name: string;
  buyer_company: string | null;
  email: string;
  phone: string | null;
  country_code: string | null;
  quantity: number | null;
  /** The price of the product in the catalogue, to start the order with. */
  price: string | null;
  currency: string | null;
  message: string | null;
  notes: string | null;
  locale: string | null;
  customer_order: { ulid: string; order_number: string } | null;
  handled_by: string | null;
  handled_at: string | null;
  created_at: string;
}

/** A product as buyers see it on the public page. */
export interface PublicProduct {
  id: string;
  title: string;
  description: string | null;
  price: string | null;
  currency: string | null;
  min_quantity: number | null;
  lead_time_days: number | null;
  photos: { ulid: string }[];
  in_stock: number;
  waste_types: string[];
  waste_kg_per_piece: string;
  recycled_content_pct: number | null;
  composition: string | null;
  upcycled_kg: string;
}

/** The public page of a catalogue. */
export interface PublicCatalogue {
  company: { name: string; city: string | null; website: string | null; has_logo: boolean };
  title: string | null;
  intro: string | null;
  contact_email: string | null;
  contact_phone: string | null;
  products: PublicProduct[];
}

/** The address buyers open (no account needed). */
export const catalogueLink = (token: string): string => `${location.origin}/catalogue/${token}`;
