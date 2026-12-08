import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, input, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoDirective } from '@jsverse/transloco';
import { ButtonDirective } from 'primeng/button';
import { Tab, TabList, TabPanel, TabPanels, Tabs } from 'primeng/tabs';

import { Api } from '../../core/api/api';
import { Session } from '../../core/auth/session';
import { CountryPipe, DatePipe, KgPipe, MoneyPipe, NumberPipe } from '../../core/format/pipes';
import { Dialogs } from '../../ui/dialog';
import { IconComponent } from '../../ui/icon';
import { KpiComponent, PageHeaderComponent, StatusComponent } from '../../ui/page';
import { PagerComponent } from '../../ui/pager';
import { StateComponent } from '../../ui/state';
import { PartyDialog } from './partners';
import { Party, statusTone } from './production-data';

type Kind = 'clients' | 'suppliers';

interface Money { currency: string }
interface Month { month: string; orders_started?: number; pieces_produced?: number; pieces_delivered?: number; cutting_waste_kg?: string; lots?: number; purchase_value?: string }

interface ClientPage {
  party: Party;
  summary: {
    orders: number; by_status: Record<string, number>; articles: number; customer_orders: number;
    pieces_planned: number; pieces_produced: number; pieces_delivered: number; first_started_on: string | null; last_started_on: string | null;
    cut_orders: number; fabric_kg: string; cutting_waste_kg: string; waste_pct: string | null; offcut_lots: number; offcut_kg: string;
    money: (Money & { material_cost: string; expenses: string; total_cost: string; revenue: string; gain: string; orders_with_gain: number }) | null;
  };
  monthly: Month[];
  articles: { ulid: string; reference: string; name: string; orders: number; pieces_planned: number; pieces_produced: number; cutting_waste_kg: string }[];
  orders: { ulid: string; order_number: string; status: string; article: { ulid: string; reference: string; name: string }; quantity_planned: number; quantity_produced: number | null;
    started_on: string | null; finished_on: string | null; cutting_waste_kg: string | null; total_cost: string | null }[];
}

interface SupplierPage {
  party: Party;
  summary: {
    materials: number; received_lots: number; first_received_on: string | null; last_received_on: string | null; orders: number; consumed_kg: string;
    fabric_kg: string; cutting_waste_kg: string; waste_pct: string | null; offcut_lots: number; offcut_kg: string;
    money: (Money & { purchase_value: string; unpriced_lots: number }) | null;
  };
  monthly: Month[];
  materials: { ulid: string; reference: string; name: string; unit: string; grammage_gsm: string | null; grammage_estimated: boolean; lots: number; last_received_on: string | null;
    received: string | null; consumed: string; consumed_kg: string | null; orders: number; cutting_waste_kg: string | null; offcut_kg: string | null;
    purchase_value: string | null; average_unit_cost: string | null }[];
  batches: { ulid: string; batch_number: string; received_on: string | null; material: { ulid: string; reference: string; name: string; unit: string } | null;
    quantity: string | null; purchase_value: string | null; currency_code: string | null }[];
}

/**
 * A client or a supplier on one page: what it weighs in the production. A client: its OFs, its articles, the pieces, the
 * fabric cut for it and the waste it left, and for who may see money its costs and its gain. A supplier: its materials,
 * its deliveries, where they went and the waste its fabrics left.
 */
@Component({
  imports: [NgTemplateOutlet, RouterLink, TranslocoDirective, PageHeaderComponent, StatusComponent, StateComponent, KpiComponent, ButtonDirective, IconComponent,
    DatePipe, NumberPipe, MoneyPipe, KgPipe, CountryPipe, Tabs, TabList, Tab, TabPanels, TabPanel, PagerComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-state [loading]="loading()" [error]="error()" (retry)="load()">
        @if (party(); as p) {
          <dw-page-header [title]="p.name" [subtitle]="p.code + (p.country_code ? ' · ' + (p.country_code | dwCountry) : '')" back="/production/partners" [backLabel]="t('production.partners.title')">
            <dw-status dwTitleBadge kind="member" [value]="p.is_active ? 'active' : 'suspended'" [label]="t(p.is_active ? 'common.active' : 'common.inactive')" />
            @if (canManage) { <button pButton severity="secondary" outlined type="button" (click)="edit(p)"><dw-icon>edit</dw-icon>{{ t('common.edit') }}</button> }
          </dw-page-header>

          @if (client(); as c) {
            <div class="dw-grid-4 kpis">
              <dw-kpi [label]="t('production.partner.orders')" [value]="c.summary.orders | dwNumber" [hint]="statusLine(c.summary.by_status, t)" />
              <dw-kpi [label]="t('production.partner.pieces')" [value]="(c.summary.pieces_produced | dwNumber) + ' / ' + (c.summary.pieces_planned | dwNumber)"
                [hint]="t('production.partner.delivered', { count: (c.summary.pieces_delivered | dwNumber) })" />
              <dw-kpi [label]="t('production.partner.cuttingWaste')" [value]="c.summary.cutting_waste_kg | dwKg: 'auto'"
                [hint]="c.summary.waste_pct === null ? t('production.partner.noCut') : t('production.partner.ofFabric', { pct: (+c.summary.waste_pct | dwNumber: 1), kg: (c.summary.fabric_kg | dwKg: 'auto') })" />
              <dw-kpi [label]="t('production.partner.offcuts')" [value]="c.summary.offcut_kg | dwKg: 'auto'" [hint]="t('production.material.wasteLots', { count: c.summary.offcut_lots })" />
            </div>
            @if (c.summary.money; as money) {
              <div class="dw-grid-4 kpis">
                <dw-kpi [label]="t('production.partner.materialCost')" [value]="money.material_cost | dwMoney: money.currency" [hint]="t('production.partner.expenses', { amount: (money.expenses | dwMoney: money.currency) })" />
                <dw-kpi [label]="t('production.partner.totalCost')" [value]="money.total_cost | dwMoney: money.currency" [hint]="t('production.partner.totalCostHint')" />
                <dw-kpi [label]="t('production.partner.revenue')" [value]="money.orders_with_gain ? (money.revenue | dwMoney: money.currency) : '—'" [hint]="t('production.partner.withGain', { count: money.orders_with_gain })" />
                <dw-kpi [label]="t('production.partner.gain')" [value]="money.orders_with_gain ? (money.gain | dwMoney: money.currency) : '—'" [tone]="+money.gain < 0 ? 'warning' : 'success'"
                  [hint]="money.orders_with_gain && +money.revenue > 0 ? t('production.partner.margin', { pct: ((+money.gain / +money.revenue * 100) | dwNumber: 1) }) : t('production.partner.gainHint')" />
              </div>
            }
          }
          @if (supplier(); as s) {
            <div class="dw-grid-4 kpis">
              <dw-kpi [label]="t('production.received.title')" [value]="s.summary.received_lots | dwNumber"
                [hint]="s.summary.first_received_on ? t('production.partner.between', { from: (s.summary.first_received_on | dwDate), to: (s.summary.last_received_on | dwDate) }) : t('production.received.empty')" />
              <dw-kpi [label]="t('production.partner.consumed')" [value]="s.summary.consumed_kg | dwKg: 'auto'" [hint]="t('production.partner.inOrders', { count: s.summary.orders, materials: s.summary.materials })" />
              <dw-kpi [label]="t('production.partner.cuttingWaste')" [value]="s.summary.cutting_waste_kg | dwKg: 'auto'"
                [hint]="s.summary.waste_pct === null ? t('production.partner.noCut') : t('production.partner.ofFabric', { pct: (+s.summary.waste_pct | dwNumber: 1), kg: (s.summary.fabric_kg | dwKg: 'auto') })" />
              @if (s.summary.money; as money) {
                <dw-kpi [label]="t('production.received.purchaseValue')" [value]="money.purchase_value | dwMoney: money.currency"
                  [hint]="money.unpriced_lots ? t('production.material.unpriced', { count: money.unpriced_lots }) : t('production.partner.offcutsLine', { kg: (s.summary.offcut_kg | dwKg: 'auto') })"
                  [tone]="money.unpriced_lots ? 'warning' : 'neutral'" />
              } @else {
                <dw-kpi [label]="t('production.partner.offcuts')" [value]="s.summary.offcut_kg | dwKg: 'auto'" [hint]="t('production.material.wasteLots', { count: s.summary.offcut_lots })" />
              }
            </div>
          }

          @if (months().length > 0) {
            <section class="dw-panel">
              <div class="dw-panel-head"><h2 class="dw-h2">{{ t('production.partner.monthly') }}</h2><span class="dw-spacer"></span>
                <span class="dw-faint legend">{{ t(kind() === 'clients' ? 'production.partner.monthlyClient' : (money ? 'production.partner.monthlySupplierMoney' : 'production.partner.monthlySupplier')) }}</span></div>
              <div class="dw-panel-body months">
                @for (m of months(); track m.month) {
                  <div class="month">
                    <span class="name">{{ m.month + '-01' | dwDate: 'month' }}</span>
                    <div class="track"><span [style.inline-size.%]="m.share"></span></div>
                    <strong>{{ m.value }}</strong>
                    <span class="dw-faint more">{{ m.more }}</span>
                  </div>
                }
              </div>
            </section>
          }

          <div class="dw-panel">
            @if (client(); as c) {
              <p-tabs [value]="0">
                <p-tablist>
                  <p-tab [value]="0">{{ t('production.of.title') }} ({{ c.summary.orders }})</p-tab>
                  <p-tab [value]="1">{{ t('production.articles.title') }} ({{ c.articles.length }})</p-tab>
                  <p-tab [value]="2">{{ t('production.partner.contact') }}</p-tab>
                </p-tablist>
                <p-tabpanels>
                  <p-tabpanel [value]="0">
                    @if (c.orders.length === 0) { <p class="empty">{{ t('production.of.empty') }}</p> } @else {
                      <div class="scroll"><table class="dw-table">
                        <thead><tr><th>{{ t('production.of.number') }}</th><th>{{ t('production.articles.one') }}</th><th class="num">{{ t('production.of.producedPlanned') }}</th>
                          <th>{{ t('production.of.startedOn') }}</th><th class="num">{{ t('production.partner.cuttingWaste') }}</th>@if (money) { <th class="num">{{ t('production.partner.totalCost') }}</th> }<th>{{ t('fields.status') }}</th></tr></thead>
                        <tbody>
                          @for (o of c.orders.slice(page() * 25, page() * 25 + 25); track o.ulid) {
                            <tr>
                              <td><a class="dw-mono" [routerLink]="['/production/manufacturing-orders', o.ulid]">{{ o.order_number }}</a></td>
                              <td><a [routerLink]="['/production/articles', o.article.ulid]">{{ o.article.reference }}</a>@if (o.article.name !== o.article.reference) { <div class="dw-faint">{{ o.article.name }}</div> }</td>
                              <td class="num">{{ o.quantity_produced === null ? '—' : (o.quantity_produced | dwNumber) }} <span class="dw-faint">/ {{ o.quantity_planned | dwNumber }}</span></td>
                              <td>{{ o.started_on | dwDate }}@if (o.finished_on) { <div class="dw-faint">→ {{ o.finished_on | dwDate }}</div> }</td>
                              <td class="num">{{ o.cutting_waste_kg === null ? '—' : (o.cutting_waste_kg | dwKg) }}</td>
                              @if (money) { <td class="num">{{ o.total_cost === null ? '—' : (o.total_cost | dwMoney: currency) }}</td> }
                              <td><dw-status kind="accreditation" [value]="tone(o.status)" [label]="t('production.ofStatus.' + o.status)" /></td>
                            </tr>
                          }
                        </tbody>
                      </table></div>
                      <dw-pager [total]="c.orders.length" [(page)]="page" />
                      @if (c.summary.orders > c.orders.length) { <p class="dw-faint more-note">{{ t('production.partner.latest', { count: c.orders.length, total: c.summary.orders }) }}</p> }
                    }
                  </p-tabpanel>
                  <p-tabpanel [value]="1">
                    @if (c.articles.length === 0) { <p class="empty">{{ t('production.articles.empty') }}</p> } @else {
                      <div class="scroll"><table class="dw-table">
                        <thead><tr><th>{{ t('production.articles.one') }}</th><th class="num">{{ t('production.of.title') }}</th><th class="num">{{ t('production.of.producedPlanned') }}</th><th class="num">{{ t('production.partner.cuttingWaste') }}</th></tr></thead>
                        <tbody>
                          @for (a of c.articles; track a.ulid) {
                            <tr>
                              <td><a [routerLink]="['/production/articles', a.ulid]">{{ a.reference }}</a>@if (a.name !== a.reference) { <div class="dw-faint">{{ a.name }}</div> }</td>
                              <td class="num">{{ a.orders | dwNumber }}</td>
                              <td class="num">{{ a.pieces_produced | dwNumber }} <span class="dw-faint">/ {{ a.pieces_planned | dwNumber }}</span></td>
                              <td class="num">{{ +a.cutting_waste_kg > 0 ? (a.cutting_waste_kg | dwKg) : '—' }}</td>
                            </tr>
                          }
                        </tbody>
                      </table></div>
                    }
                  </p-tabpanel>
                  <p-tabpanel [value]="2"><ng-container *ngTemplateOutlet="contact" /></p-tabpanel>
                </p-tabpanels>
              </p-tabs>
            }
            @if (supplier(); as s) {
              <p-tabs [value]="0">
                <p-tablist>
                  <p-tab [value]="0">{{ t('production.materials.title') }} ({{ s.materials.length }})</p-tab>
                  <p-tab [value]="1">{{ t('production.received.title') }} ({{ s.summary.received_lots }})</p-tab>
                  <p-tab [value]="2">{{ t('production.partner.contact') }}</p-tab>
                </p-tablist>
                <p-tabpanels>
                  <p-tabpanel [value]="0">
                    @if (s.materials.length === 0) { <p class="empty">{{ t('production.partner.noMaterial') }}</p> } @else {
                      <div class="scroll"><table class="dw-table">
                        <thead><tr><th>{{ t('production.materials.one') }}</th><th class="num">{{ t('production.received.title') }}</th><th class="num">{{ t('production.received.received') }}</th>
                          <th class="num">{{ t('production.partner.consumed') }}</th><th class="num">{{ t('production.partner.cuttingWaste') }}</th><th class="num">{{ t('production.partner.offcuts') }}</th>
                          @if (money) { <th class="num">{{ t('production.received.purchaseValue') }}</th><th class="num">{{ t('production.partner.averagePrice') }}</th> }</tr></thead>
                        <tbody>
                          @for (m of s.materials.slice(page() * 25, page() * 25 + 25); track m.ulid) {
                            <tr>
                              <td><a [routerLink]="['/production/catalog', m.ulid]">{{ m.reference }}</a><div class="dw-faint">{{ m.name }}@if (m.grammage_gsm) { · @if (m.grammage_estimated) { ≈ }{{ +m.grammage_gsm }} g/m² }</div></td>
                              <td class="num">{{ m.lots | dwNumber }}@if (m.last_received_on) { <div class="dw-faint">{{ m.last_received_on | dwDate }}</div> }</td>
                              <td class="num">{{ m.received === null ? '—' : (m.received | dwNumber: 1) + ' ' + m.unit }}</td>
                              <td class="num">{{ +m.consumed > 0 ? (m.consumed | dwNumber: 1) + ' ' + m.unit : '—' }}@if (m.consumed_kg && m.unit !== 'kg') { <div class="dw-faint">{{ m.consumed_kg | dwKg }}</div> }
                                @if (m.orders) { <div class="dw-faint">{{ t('production.partner.ofCount', { count: m.orders }) }}</div> }</td>
                              <td class="num">{{ m.cutting_waste_kg === null ? '—' : (m.cutting_waste_kg | dwKg) }}</td>
                              <td class="num">{{ m.offcut_kg === null ? '—' : (m.offcut_kg | dwKg) }}</td>
                              @if (money) {
                                <td class="num">{{ m.lots ? (m.purchase_value | dwMoney: currency) : '—' }}</td>
                                <td class="num">{{ m.average_unit_cost === null ? '—' : (m.average_unit_cost | dwMoney: currency : true) + ' / ' + m.unit }}</td>
                              }
                            </tr>
                          }
                        </tbody>
                      </table></div>
                      <dw-pager [total]="s.materials.length" [(page)]="page" />
                    }
                  </p-tabpanel>
                  <p-tabpanel [value]="1">
                    @if (s.batches.length === 0) { <p class="empty">{{ t('production.received.empty') }}</p> } @else {
                      <div class="scroll"><table class="dw-table">
                        <thead><tr><th>{{ t('production.received.receivedOn') }}</th><th>{{ t('production.received.number') }}</th><th>{{ t('production.materials.one') }}</th>
                          <th class="num">{{ t('production.received.received') }}</th>@if (money) { <th class="num">{{ t('production.received.purchaseValue') }}</th> }</tr></thead>
                        <tbody>
                          @for (b of s.batches.slice(lotPage() * 25, lotPage() * 25 + 25); track b.ulid) {
                            <tr>
                              <td>{{ b.received_on | dwDate }}</td>
                              <td class="dw-mono">{{ b.batch_number }}</td>
                              <td>@if (b.material) { <a [routerLink]="['/production/catalog', b.material.ulid]">{{ b.material.reference }}</a> <span class="dw-faint">{{ b.material.name }}</span> } @else { — }</td>
                              <td class="num">{{ b.quantity === null ? '—' : (b.quantity | dwNumber: 1) + ' ' + (b.material?.unit ?? '') }}</td>
                              @if (money) { <td class="num">{{ b.purchase_value === null ? '—' : (b.purchase_value | dwMoney: b.currency_code) }}</td> }
                            </tr>
                          }
                        </tbody>
                      </table></div>
                      <dw-pager [total]="s.batches.length" [(page)]="lotPage" />
                      @if (s.summary.received_lots > s.batches.length) { <p class="dw-faint more-note">{{ t('production.partner.latestLots', { count: s.batches.length, total: s.summary.received_lots }) }}</p> }
                    }
                  </p-tabpanel>
                  <p-tabpanel [value]="2"><ng-container *ngTemplateOutlet="contact" /></p-tabpanel>
                </p-tabpanels>
              </p-tabs>
            }
          </div>

          <ng-template #contact>
            <div class="dw-panel-body">
              <dl class="dw-facts">
                <div><dt>{{ t('fields.code') }}</dt><dd class="dw-mono">{{ p.code }}</dd></div>
                <div><dt>{{ t('production.country') }}</dt><dd>{{ p.country_code ? (p.country_code | dwCountry) : '—' }}</dd></div>
                <div><dt>{{ t('providers.contact') }}</dt><dd>{{ p.contact_name ?? '—' }}</dd></div>
                <div><dt>{{ t('fields.phone') }}</dt><dd>{{ p.phone ?? '—' }}</dd></div>
                <div><dt>{{ t('fields.email') }}</dt><dd>@if (p.email) { <a [href]="'mailto:' + p.email">{{ p.email }}</a> } @else { — }</dd></div>
                @if (p.notes) { <div><dt>{{ t('fields.notes') }}</dt><dd>{{ p.notes }}</dd></div> }
              </dl>
            </div>
          </ng-template>
        }
      </dw-state>
    </ng-container>
  `,
  styles: `
    .kpis { margin-block-end: var(--dw-4); }
    section.dw-panel { margin-block-end: var(--dw-4); }
    .legend { font-size: 12.5px; }
    .months { display: grid; gap: 6px; }
    .month { display: grid; grid-template-columns: 110px minmax(0, 1fr) 110px minmax(0, 1.2fr); gap: var(--dw-3); align-items: center; font-size: 13px; }
    .month .name { text-transform: capitalize; } .month strong { text-align: end; font-variant-numeric: tabular-nums; } .month .more { font-size: 12px; }
    .track { display: flex; height: 12px; border-radius: 4px; background: var(--dw-line-soft); overflow: hidden; }
    .track span { background: var(--dw-primary); border-radius: 4px; }
    .empty { margin: 0; padding: var(--dw-5) var(--dw-4); text-align: center; color: var(--dw-ink-3); }
    .scroll { overflow-x: auto; } table { inline-size: 100%; }
    .num { text-align: end; white-space: nowrap; }
    .more-note { margin: 0; padding: var(--dw-2) var(--dw-4) var(--dw-3); font-size: 12.5px; }
    .dw-facts dd { overflow-wrap: anywhere; white-space: normal; min-inline-size: 0; }
    @media (max-width: 700px) { .month { grid-template-columns: 80px minmax(0, 1fr) 80px; } .month .more { display: none; } }
  `,
})
export class PartnerDetailPage {
  readonly ulid = input.required<string>();
  /** From the route: whose page it is. */
  readonly kind = input.required<Kind>();

  private readonly api = inject(Api);
  private readonly dialog = inject(Dialogs);
  private readonly session = inject(Session);
  private readonly kg = new KgPipe();
  private readonly number = new NumberPipe();
  private readonly moneyPipe = new MoneyPipe();

  protected get canManage(): boolean {
    return this.session.canEditProduction();
  }
  protected readonly money = this.session.can('production.finance.view');
  protected readonly currency = this.session.company()?.currency_code ?? null;
  protected readonly tone = statusTone;
  protected readonly page = signal(0);
  protected readonly lotPage = signal(0);
  protected readonly data = signal<ClientPage | SupplierPage | null>(null);
  protected readonly loading = signal(true);
  protected readonly error = signal<unknown>(null);
  protected readonly party = computed(() => this.data()?.party ?? null);
  protected readonly client = computed(() => (this.kind() === 'clients' ? (this.data() as ClientPage | null) : null));
  protected readonly supplier = computed(() => (this.kind() === 'suppliers' ? (this.data() as SupplierPage | null) : null));

  /** Month by month: a client by the pieces delivered, a supplier by what it delivered (its value, for who sees money). */
  protected readonly months = computed(() => {
    const data = this.data();
    if (!data) {
      return [];
    }
    const client = this.kind() === 'clients';
    const main = (m: Month): number => (client ? (m.pieces_delivered ?? 0) : this.money ? +(m.purchase_value ?? 0) : (m.lots ?? 0));
    const max = Math.max(...data.monthly.map(main), 0.001);

    return data.monthly.map((m) => ({
      month: m.month,
      share: (main(m) / max) * 100,
      value: client ? this.number.transform(m.pieces_delivered ?? 0) : this.money ? this.moneyPipe.transform(m.purchase_value ?? '0', data.summary.money?.currency ?? this.currency) : this.number.transform(m.lots ?? 0),
      more: [
        client && m.orders_started ? `${m.orders_started} OF` : '',
        !client && this.money && m.lots ? `${m.lots} lot${m.lots > 1 ? 's' : ''}` : '',
        m.cutting_waste_kg && +m.cutting_waste_kg > 0 ? `✂ ${this.kg.transform(m.cutting_waste_kg)}` : '',
      ].filter(Boolean).join(' · '),
    }));
  });

  constructor() {
    queueMicrotask(() => this.load());
  }

  protected load(): void {
    this.loading.set(this.data() === null);
    this.error.set(null);
    this.api.get<ClientPage | SupplierPage>(`production/${this.kind()}/${this.ulid()}`).subscribe({
      next: (data) => {
        this.data.set(data);
        this.loading.set(false);
      },
      error: (error: unknown) => {
        this.error.set(error);
        this.loading.set(false);
      },
    });
  }

  /** "12 completed · 3 in progress · 1 planned". */
  protected statusLine(byStatus: Record<string, number>, t: (key: string) => string): string {
    return ['completed', 'in_progress', 'planned', 'cancelled'].filter((status) => byStatus[status]).map((status) => `${byStatus[status]} ${t('production.ofStatus.' + status).toLowerCase()}`).join(' · ');
  }

  protected edit(party: Party): void {
    this.dialog.open<PartyDialog, { kind: Kind; party: Party }, Party>(PartyDialog, { data: { kind: this.kind(), party } }).afterClosed().subscribe((saved) => saved && this.load());
  }
}
