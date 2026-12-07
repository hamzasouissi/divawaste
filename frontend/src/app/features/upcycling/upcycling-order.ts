import { ChangeDetectionStrategy, Component, OnInit, computed, inject, input, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoDirective } from '@jsverse/transloco';
import { firstValueFrom } from 'rxjs';
import { ButtonDirective } from 'primeng/button';
import { InputText } from 'primeng/inputtext';

import { Api } from '../../core/api/api';
import { Session } from '../../core/auth/session';
import { Toast } from '../../core/feedback/toast';
import { DatePipe, KgPipe, MoneyPipe, NumberPipe } from '../../core/format/pipes';
import { DateComponent } from '../../ui/date';
import { DIALOG_PARTS, DialogRef, Dialogs, dialogData } from '../../ui/dialog';
import { FIELD } from '../../ui/field';
import { IconComponent } from '../../ui/icon';
import { SegmentedComponent } from '../../ui/more';
import { KpiComponent, PageHeaderComponent, StatusComponent } from '../../ui/page';
import { StateComponent } from '../../ui/state';
import { ConsumptionsDialog, ExpenseDialog, ExpenseDialogData, ProducedLotDialog, ProducedLotDialogData } from '../production/of-detail';
import { ManufacturingOrder, OfExpense, ProducedLot, statusTone } from '../production/production-data';
import { AvailableLot, UpcyclingOrder, asProduction } from './upcycling-data';
import { UpcyclingOrderDialog } from './upcycling';

/**
 * The lots an order can use, its waste types first. Each lot is used whole, or a part of it typed in kg: that part is
 * split off and used, the rest stays on site as a lot of its own. A lot used never comes back.
 */
@Component({
  imports: [TranslocoDirective, ButtonDirective, InputText, NumberPipe, DatePipe, ...FIELD, ...DIALOG_PARTS, DateComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-dialog-title>{{ t('upcycling.use.title') }} — {{ data.order_number }}</dw-dialog-title>
      <div class="dw-dialog-body dw-stack-sm">
        <p class="dw-muted">{{ t('upcycling.use.hint') }}</p>
        <div class="bar">
          <label class="all"><input type="checkbox" [checked]="all()" (change)="setAll($any($event.target).checked)" /> {{ t('upcycling.use.allTypes') }}</label>
          <dw-field class="day" [label]="t('upcycling.use.usedOn')"><dw-date [value]="usedOn()" (valueChange)="usedOn.set($event)" [max]="today" /></dw-field>
        </div>
        @if (loading()) { <p class="dw-muted">{{ t('common.loading') }}</p> }
        @else if (lots().length === 0) { <p class="empty">{{ t(all() ? 'upcycling.use.noneAtAll' : 'upcycling.use.none') }}</p> }
        @else {
          <div class="scroll">
            <table class="dw-table">
              <thead><tr><th></th><th>{{ t('lots.number') }}</th><th>{{ t('fields.wasteType') }}</th><th>{{ t('fields.site') }}</th><th class="num">{{ t('upcycling.use.weight') }}</th><th class="num">{{ t('upcycling.use.take') }}</th></tr></thead>
              <tbody>
                @for (lot of lots(); track lot.ulid) {
                  <tr [class.on]="chosen()[lot.ulid] !== undefined" [class.other]="!lot.matches_recipe">
                    <td><input type="checkbox" [checked]="chosen()[lot.ulid] !== undefined" (change)="pick(lot, $any($event.target).checked)" [attr.aria-label]="lot.lot_number" /></td>
                    <td><span class="dw-mono">{{ lot.lot_number }}</span><div class="dw-faint sub">{{ lot.generated_at | dwDate }}</div></td>
                    <td><b>{{ lot.waste_type.code }}</b>&nbsp;<span class="dw-faint">{{ lot.waste_type.name }}</span>@if (lot.composition.length > 0) { <div class="dw-faint sub">{{ label(lot) }}</div> }</td>
                    <td>{{ lot.site.name }}<div class="dw-faint sub">{{ lot.zone.name }}</div></td>
                    <td class="num">{{ +lot.net_weight_kg | dwNumber: 3 }} kg</td>
                    <td class="num">
                      @if (chosen()[lot.ulid] !== undefined) {
                        <input pInputText class="kg" inputmode="decimal" [value]="chosen()[lot.ulid]" (input)="weigh(lot, $any($event.target).value)" [attr.aria-label]="t('upcycling.use.take')" />
                      }
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        }
        <p class="total"><strong>{{ total() | dwNumber: 3 }} kg</strong> {{ t('upcycling.use.selected', { count: count() }) }}
          @if (remaining() !== null) { <span class="dw-faint">· {{ t('upcycling.use.remaining', { kg: (remaining()! | dwNumber: 3) }) }}</span> }</p>
        @if (invalid()) { <p class="error">{{ t('upcycling.use.tooMuch') }}</p> }
      </div>
      <div class="dw-dialog-foot">
        <button pButton type="button" severity="secondary" outlined dwDialogClose>{{ t('common.cancel') }}</button>
        <button pButton type="button" [disabled]="busy() || count() === 0 || invalid()" (click)="submit()">{{ t('upcycling.use.confirm', { count: count() }) }}</button>
      </div>
    </ng-container>
  `,
  styles: `
    .dw-dialog-body { inline-size: min(880px, 94vw); }
    .bar { display: flex; flex-wrap: wrap; gap: 12px 24px; align-items: end; justify-content: space-between; }
    .all { display: flex; gap: 8px; align-items: center; font-size: 13.5px; cursor: pointer; } .day { inline-size: 200px; }
    .scroll { max-block-size: 46vh; overflow: auto; border: 1px solid var(--dw-line-soft); border-radius: 8px; }
    input[type='checkbox'] { inline-size: 16px; block-size: 16px; accent-color: var(--dw-primary); cursor: pointer; }
    tr.on { background: var(--dw-primary-soft); } tr.other td:nth-child(3) b { color: var(--dw-ink-3); }
    .num { text-align: end; font-variant-numeric: tabular-nums; white-space: nowrap; } .sub { font-size: 12px; margin-block-start: 2px; }
    .kg { inline-size: 96px; text-align: end; }
    .total { margin: 0; font-variant-numeric: tabular-nums; } .empty { margin: 0; padding: 16px 0; color: var(--dw-ink-3); }
    .error { margin: 0; color: var(--dw-danger); font-size: 13px; }
  `,
})
export class UseLotsDialog implements OnInit {
  protected readonly data = dialogData<UpcyclingOrder>();
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly ref = inject(DialogRef);

  protected readonly today = new Date().toISOString().slice(0, 10);
  protected readonly all = signal(false);
  protected readonly usedOn = signal(this.today);
  protected readonly loading = signal(true);
  protected readonly busy = signal(false);
  protected readonly lots = signal<AvailableLot[]>([]);
  /** The lots picked, with the kg typed for each (its whole weight to begin with). */
  protected readonly chosen = signal<Record<string, string>>({});
  protected readonly count = computed(() => Object.keys(this.chosen()).length);
  protected readonly total = computed(() => Object.values(this.chosen()).reduce((sum, kg) => sum + (Number(kg.replace(',', '.')) || 0), 0));
  /** What the order still needs of waste, from its recipe, once these lots are used. */
  protected readonly remaining = computed(() => this.data.needed_kg === null ? null : Math.max(0, Number(this.data.needed_kg) - Number(this.data.used_kg) - this.total()));
  /** A weight above the lot's, empty or not a number. */
  protected readonly invalid = computed(() => this.lots().some((lot) => {
    const kg = this.chosen()[lot.ulid];
    const value = kg === undefined ? null : Number(kg.replace(',', '.'));

    return value !== null && (!(value > 0) || value > Number(lot.net_weight_kg));
  }));

  ngOnInit(): void {
    this.load();
  }

  protected setAll(all: boolean): void {
    this.all.set(all);
    this.load();
  }

  private load(): void {
    this.loading.set(true);
    this.api.all<AvailableLot>(`upcycling/orders/${this.data.ulid}/available-lots`, this.all() ? { all: true } : {}).subscribe({
      next: (lots) => {
        this.lots.set(lots);
        this.loading.set(false);
      },
      error: (error) => {
        this.toast.error(error);
        this.loading.set(false);
      },
    });
  }

  protected label(lot: AvailableLot): string {
    return lot.composition.map((line) => `${line.material} ${Number(line.pct)}%`).join(' / ');
  }

  protected pick(lot: AvailableLot, on: boolean): void {
    this.chosen.update((chosen) => {
      const next = { ...chosen };
      if (on) {
        next[lot.ulid] = String(Number(lot.net_weight_kg));
      } else {
        delete next[lot.ulid];
      }

      return next;
    });
  }

  protected weigh(lot: AvailableLot, kg: string): void {
    this.chosen.update((chosen) => ({ ...chosen, [lot.ulid]: kg }));
  }

  protected async submit(): Promise<void> {
    this.busy.set(true);
    const weights = Object.fromEntries(this.lots().map((lot) => [lot.ulid, lot.net_weight_kg]));
    const lines = Object.entries(this.chosen()).map(([lot, kg]) => {
      const value = kg.trim().replace(',', '.');

      // The whole lot: no weight sent, so it is used as it is (no split for a rounding).
      return Number(value) === Number(weights[lot]) ? { lot } : { lot, weight_kg: value };
    });
    try {
      this.ref.close(await firstValueFrom(this.api.post<UpcyclingOrder>(`upcycling/orders/${this.data.ulid}/lots`, { lots: lines, used_on: this.usedOn() || null })));
      this.toast.success('upcycling.use.done');
    } catch (error) {
      this.toast.error(error);
    } finally {
      this.busy.set(false);
    }
  }
}

/**
 * One upcycling order on one page: the waste it needs and used, lot by lot back to the OF and the reason that made it
 * waste; what its products are made of and how much of them is recycled; the pieces made; and what it cost and is worth,
 * the material of its waste included.
 */
@Component({
  imports: [RouterLink, TranslocoDirective, PageHeaderComponent, StatusComponent, StateComponent, KpiComponent, ButtonDirective, IconComponent, DatePipe, NumberPipe, MoneyPipe, KgPipe,
    SegmentedComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-state [loading]="loading()" [error]="error()" (retry)="load()">
        @if (order(); as o) {
          <dw-page-header [title]="t('upcycling.orders.detail', { number: o.order_number })" back="/upcycling" [backLabel]="t('upcycling.orders.title')">
            <dw-status dwTitleBadge kind="accreditation" [value]="tone(o.status)" [label]="t('production.ofStatus.' + o.status)" />
            @if (canManage) { <button pButton severity="secondary" outlined type="button" (click)="edit(o)"><dw-icon>edit</dw-icon>{{ t('common.edit') }}</button> }
          </dw-page-header>

          <nav class="chain" [attr.aria-label]="t('production.of.chain')">
            <span class="node"><small>{{ t('production.clients.one') }}</small><strong>{{ o.client?.name ?? '—' }}</strong></span>
            <dw-icon>chevron_right</dw-icon>
            <span class="node"><small>{{ t('production.orders.one') }}</small>
              @if (o.customer_order) { <a class="dw-mono" [routerLink]="['/production/orders', o.customer_order.ulid]">{{ o.customer_order.order_number }}</a> } @else { <strong>{{ t('production.of.noOrder') }}</strong> }
            </span>
            <dw-icon>chevron_right</dw-icon>
            <span class="node current"><small>{{ t('upcycling.orders.one') }}</small><strong class="dw-mono">{{ o.order_number }}</strong></span>
            <dw-icon>chevron_right</dw-icon>
            <span class="node"><small>{{ t('upcycling.articles.one') }}</small><strong>{{ o.article?.reference }}</strong> <span class="dw-faint">{{ o.article?.name }}</span></span>
            <span class="node dates"><small>{{ t(o.finished_on ? 'production.of.period' : 'production.of.startedOn') }}</small><strong>{{ o.started_on | dwDate }}@if (o.finished_on) { → {{ o.finished_on | dwDate }} }</strong></span>
          </nav>

          <div class="dw-grid-4 kpis">
            <dw-kpi [label]="t('upcycling.orders.usedNeeded')" [value]="(o.used_kg | dwKg) + (o.needed_kg !== null ? ' / ' + (+o.needed_kg | dwNumber: 1) : '')"
              [hint]="t('upcycling.orders.lotsUsed', { count: o.lots_used })" tone="success" />
            <dw-kpi [label]="t('production.of.producedPlanned')" [value]="(o.quantity_produced === null ? '—' : (o.quantity_produced | dwNumber)) + ' / ' + (o.quantity_planned | dwNumber)"
              [hint]="o.waste_kg_per_piece ? t('upcycling.orders.perPiece', { kg: (+o.waste_kg_per_piece | dwNumber: 3) }) : ''" />
            <dw-kpi [label]="t('upcycling.orders.recycled')" [value]="o.recycled_content?.pct === null || o.recycled_content?.pct === undefined ? '—' : ((o.recycled_content!.pct | dwNumber: 1) + ' %')"
              [hint]="o.recycled_content?.unknown_materials ? t('upcycling.orders.recycledUnknown') : t('upcycling.orders.recycledHint')" />
            @if (o.finance?.waste; as w) {
              <dw-kpi [label]="t('production.finance.gain')" [value]="w.gain === null ? t('production.finance.notCalculable') : (w.gain | dwMoney: o.finance!.currency)"
                [tone]="w.gain === null ? 'neutral' : (+w.gain >= 0 ? 'success' : 'danger')"
                [hint]="w.gain === null ? t('upcycling.orders.gainNeeds') : t('production.finance.margin', { pct: (w.margin_pct | dwNumber: 1) })" />
            } @else {
              <dw-kpi [label]="t('upcycling.orders.composition')" [value]="o.composition?.label ?? '—'" />
            }
          </div>

          <dw-segmented class="tabs" [options]="tabs(t, !!o.finance)" [value]="tab()" (valueChange)="tab.set($any($event))" [ariaLabel]="t('upcycling.orders.one')" />
          <div class="dw-stack">
            @switch (tab()) {
            @case ('waste') {
              <section class="dw-panel">
                <div class="dw-panel-head">
                  <h2 class="dw-h2">{{ t('upcycling.orders.needs') }}</h2>
                  @if (canUse(o)) { <button pButton size="small" type="button" (click)="use(o)"><dw-icon>add</dw-icon>{{ t('upcycling.use.title') }}</button> }
                </div>
                @if ((o.needs ?? []).length === 0) { <p class="empty">{{ t('upcycling.orders.noRecipe') }}</p> } @else {
                  <div class="scroll">
                    <table class="dw-table">
                      <thead><tr><th>{{ t('fields.wasteType') }}</th><th class="num">{{ t('upcycling.articles.kgPerPiece') }}</th><th class="num">{{ t('upcycling.orders.needed', { pieces: (o.quantity_planned | dwNumber) }) }}</th><th class="num">{{ t('upcycling.orders.used') }}</th><th></th></tr></thead>
                      <tbody>
                        @for (need of o.needs; track need.waste_type) {
                          <tr>
                            <td><b>{{ need.code }}</b>&nbsp;<span class="dw-faint">{{ need.name }}</span></td>
                            <td class="num">{{ need.kg_per_piece === null ? '—' : (+need.kg_per_piece | dwNumber: 3) + ' kg' }}</td>
                            <td class="num">{{ need.needed_kg === null ? '—' : (+need.needed_kg | dwNumber: 3) + ' kg' }}</td>
                            <td class="num"><strong>{{ +need.used_kg | dwNumber: 3 }} kg</strong></td>
                            <td class="track-cell">@if (need.needed_kg !== null && +need.needed_kg > 0) { <span class="track"><span [style.inline-size.%]="share(need.used_kg, need.needed_kg)"></span></span> }</td>
                          </tr>
                        }
                      </tbody>
                    </table>
                  </div>
                }
              </section>
              <section class="dw-panel">
                <div class="dw-panel-head"><h2 class="dw-h2">{{ t('upcycling.orders.lots') }}</h2></div>
                @if ((o.lots ?? []).length === 0) { <p class="empty">{{ t('upcycling.orders.noLots') }}</p> } @else {
                  <div class="scroll">
                    <table class="dw-table">
                      <thead><tr><th>{{ t('lots.number') }}</th><th>{{ t('fields.wasteType') }}</th><th>{{ t('upcycling.orders.origin') }}</th><th class="num">{{ t('upcycling.use.weight') }}</th><th>{{ t('upcycling.use.usedOn') }}</th>
                        @if (o.finance) { <th class="num">{{ t('upcycling.orders.value') }}</th> }</tr></thead>
                      <tbody>
                        @for (lot of o.lots; track lot.lot) {
                          <tr>
                            <td><a class="dw-mono" [routerLink]="['/lots', lot.lot]">{{ lot.lot_number }}</a><div class="dw-faint sub">{{ lot.site }}</div></td>
                            <td><b>{{ lot.waste_type.code }}</b>&nbsp;<span class="dw-faint">{{ lot.waste_type.name }}</span>
                              @if (lot.composition.length > 0) { <div class="dw-faint sub">{{ compositionOf(lot.composition) }}</div> }</td>
                            <td>
                              @if (!lot.material && !lot.scrap_reason && !lot.source_order) { <span class="dw-faint">—</span> }
                              @if (lot.source_order) { <div><span class="dw-faint">{{ t('production.of.one') }}</span> <a class="dw-mono" [routerLink]="['/production/manufacturing-orders', lot.source_order.ulid]">{{ lot.source_order.order_number }}</a></div> }
                              @if (lot.material) { <div class="sub">{{ lot.material.reference }} <span class="dw-faint">{{ lot.material.name }}</span></div> }
                              @if (lot.scrap_reason) { <div class="sub"><b>{{ lot.scrap_reason.code }}</b>&nbsp;<span class="dw-faint">{{ lot.scrap_reason.label }}</span></div> }
                            </td>
                            <td class="num"><strong>{{ +lot.weight_kg | dwNumber: 3 }} kg</strong></td>
                            <td>{{ lot.used_on | dwDate }}</td>
                            @if (o.finance) { <td class="num">{{ lot.material_value === null ? '—' : (lot.material_value | dwMoney: (lot.currency ?? o.finance.currency)) }}</td> }
                          </tr>
                        }
                      </tbody>
                    </table>
                  </div>
                }
              </section>
            }
            @case ('made') {
              <section class="dw-panel">
                <div class="dw-panel-head"><h2 class="dw-h2">{{ t('upcycling.orders.product') }}</h2></div>
                <div class="facts">
                  <div><small>{{ t('upcycling.orders.composition') }}</small><strong>{{ o.composition?.label ?? t('upcycling.orders.compositionUnknown') }}</strong>
                    @if (o.composition?.label && +(o.composition?.known_kg ?? 0) < +o.used_kg) { <span class="dw-faint">{{ t('upcycling.orders.compositionPart', { kg: (+o.composition!.known_kg | dwNumber: 1) }) }}</span> }</div>
                  <div><small>{{ t('upcycling.orders.recycled') }}</small><strong>{{ o.recycled_content?.pct === null || o.recycled_content?.pct === undefined ? '—' : ((o.recycled_content!.pct | dwNumber: 1) + ' %') }}</strong>
                    <span class="dw-faint">{{ t('upcycling.orders.recycledDetail', { waste: (+(o.recycled_content?.waste_kg ?? 0) | dwNumber: 3), other: (+(o.recycled_content?.other_kg ?? 0) | dwNumber: 3) }) }}</span></div>
                </div>
              </section>
              <section class="dw-panel">
                <div class="dw-panel-head">
                  <h2 class="dw-h2">{{ t('production.produced.title') }}</h2>
                  @if (canManage) { <button pButton text size="small" type="button" (click)="produce(o, null)"><dw-icon>add</dw-icon>{{ t('production.produced.new') }}</button> }
                </div>
                @if ((o.produced_lots ?? []).length === 0) { <p class="empty">{{ t('upcycling.orders.noPieces') }}</p> } @else {
                  <div class="scroll">
                    <table class="dw-table">
                      <thead><tr><th>{{ t('production.produced.number') }}</th><th class="num">{{ t('production.produced.quantity') }}</th><th>{{ t('production.produced.producedOn') }}</th><th>{{ t('fields.status') }}</th></tr></thead>
                      <tbody>
                        @for (lot of o.produced_lots; track lot.ulid) {
                          <tr [class.click]="canManage" (click)="canManage && produce(o, lot)">
                            <td class="dw-mono">{{ lot.lot_number }}</td><td class="num">{{ lot.quantity | dwNumber }}</td><td>{{ lot.produced_on | dwDate }}</td>
                            <td><dw-status kind="accreditation" [value]="tone(lot.status)" [label]="t('production.producedStatus.' + lot.status)" /></td>
                          </tr>
                        }
                      </tbody>
                    </table>
                  </div>
                }
              </section>
              @if ((o.materials ?? []).length > 0) {
                <section class="dw-panel">
                  <div class="dw-panel-head">
                    <h2 class="dw-h2">{{ t('upcycling.orders.otherMaterials') }}</h2>
                    @if (canManage) { <button pButton text size="small" type="button" (click)="consume(o)"><dw-icon>edit</dw-icon>{{ t('production.consumed.edit') }}</button> }
                  </div>
                  <div class="scroll">
                    <table class="dw-table">
                      <thead><tr><th>{{ t('production.materials.one') }}</th><th class="num">{{ t('production.consumed.planned') }}</th><th class="num">{{ t('production.consumed.title') }}</th></tr></thead>
                      <tbody>
                        @for (m of o.materials; track m.material) {
                          <tr><td>{{ m.reference }} <span class="dw-faint">{{ m.name }}</span></td><td class="num">{{ m.planned === null ? '—' : (+m.planned | dwNumber: 3) }} {{ m.unit }}</td><td class="num"><strong>{{ +m.consumed | dwNumber: 3 }} {{ m.unit }}</strong></td></tr>
                        }
                      </tbody>
                    </table>
                  </div>
                </section>
              }
            }
            @case ('money') {
              @if (o.finance; as f) {
                <section class="dw-panel">
                  <div class="dw-panel-head"><h2 class="dw-h2">{{ t('upcycling.orders.costWorth') }}</h2></div>
                  <dl class="money">
                    <div><dt>{{ t('upcycling.orders.wasteValue') }}</dt><dd>{{ f.waste.value | dwMoney: f.currency }}</dd></div>
                    <div><dt>{{ t('upcycling.orders.otherMaterialsCost') }}</dt><dd>{{ f.material_cost.total | dwMoney: f.currency }}</dd></div>
                    <div><dt>{{ t('production.expenses.title') }}</dt><dd>{{ f.expenses.total | dwMoney: f.currency }}</dd></div>
                    <div class="sum"><dt>{{ t('production.finance.totalCost') }}</dt><dd>{{ f.waste.total_cost | dwMoney: f.currency }}</dd></div>
                    <div><dt>{{ t('upcycling.orders.producedValue') }}</dt><dd>{{ f.revenue.produced_value === null ? '—' : (f.revenue.produced_value | dwMoney: f.currency) }}</dd></div>
                    <div class="sum"><dt>{{ t('production.finance.gain') }}</dt><dd [class.neg]="f.waste.gain !== null && +f.waste.gain < 0">{{ f.waste.gain === null ? '—' : (f.waste.gain | dwMoney: f.currency) }}</dd></div>
                  </dl>
                  @if (f.waste.unvalued_lots > 0) { <p class="dw-muted note">{{ t('upcycling.orders.unvalued', { count: f.waste.unvalued_lots }) }}</p> }
                  @if (f.waste.other_currency_lots > 0) { <p class="dw-muted note">{{ t('upcycling.orders.otherCurrency', { count: f.waste.other_currency_lots }) }}</p> }
                </section>
                <section class="dw-panel">
                  <div class="dw-panel-head">
                    <h2 class="dw-h2">{{ t('production.expenses.title') }}</h2>
                    @if (canManage) { <button pButton text size="small" type="button" (click)="expense(o, null)"><dw-icon>add</dw-icon>{{ t('production.expenses.new') }}</button> }
                  </div>
                  @if ((o.expenses ?? []).length === 0) { <p class="empty">{{ t('upcycling.orders.noExpenses') }}</p> } @else {
                    <table class="dw-table">
                      <tbody>
                        @for (e of o.expenses; track e.ulid) {
                          <tr [class.click]="canManage" (click)="canManage && expense(o, e)"><td>{{ e.description }}<div class="dw-faint sub">{{ t('production.expenseCategory.' + e.category) }} · {{ e.incurred_on | dwDate }}</div></td>
                            <td class="num">{{ e.amount | dwMoney: e.currency_code }}</td></tr>
                        }
                      </tbody>
                    </table>
                  }
                </section>
              }
            }
            }
          </div>
        }
      </dw-state>
    </ng-container>
  `,
  styles: `
    :host { display: grid; gap: var(--dw-4); }
    .chain { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; }
    .chain dw-icon { color: var(--dw-ink-3); font-size: 18px; }
    .node { display: grid; gap: 2px; padding: 8px 12px; border-radius: 10px; background: var(--dw-surface-2, var(--dw-surface)); border: 1px solid var(--dw-line-soft); }
    .node small { font-size: 11px; text-transform: uppercase; letter-spacing: 0.04em; color: var(--dw-ink-3); }
    .node.current { border-color: var(--dw-primary); } .node.dates { margin-inline-start: auto; }
    .scroll { overflow-x: auto; }
    .num { text-align: end; font-variant-numeric: tabular-nums; white-space: nowrap; } .sub { font-size: 12.5px; margin-block-start: 2px; }
    .track-cell { inline-size: 110px; }
    .track { display: block; inline-size: 96px; block-size: 4px; border-radius: 2px; background: var(--dw-surface-3, var(--dw-line-soft)); overflow: hidden; }
    .track span { display: block; block-size: 100%; border-radius: 2px; background: var(--dw-success, var(--dw-primary)); }
    .empty { margin: 0; padding: 8px 20px 20px; color: var(--dw-ink-3); }
    .facts { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); padding: 8px 20px 20px; }
    .facts div { display: grid; gap: 4px; } .facts small { font-size: 12px; color: var(--dw-ink-3); } .facts strong { font-size: 16px; } .facts span { font-size: 12.5px; }
    .money { margin: 0; padding: 4px 20px 16px; display: grid; gap: 0; }
    .money div { display: flex; justify-content: space-between; gap: 16px; padding: 8px 0; border-block-end: 1px solid var(--dw-line-soft); font-variant-numeric: tabular-nums; }
    .money div.sum { font-weight: 620; } .money dt, .money dd { margin: 0; } .money dd.neg { color: var(--dw-danger); }
    .note { margin: 0; padding: 0 20px 14px; font-size: 12.5px; }
    tr.click { cursor: pointer; } tr.click:hover { background: var(--dw-surface-2, var(--dw-line-soft)); }
  `,
})
export class UpcyclingOrderPage implements OnInit {
  readonly ulid = input.required<string>();

  private readonly api = inject(Api);
  private readonly dialog = inject(Dialogs);
  private readonly session = inject(Session);

  protected readonly tab = signal<'waste' | 'made' | 'money'>('waste');
  protected readonly order = signal<UpcyclingOrder | null>(null);
  protected readonly loading = signal(true);
  protected readonly error = signal<unknown>(null);
  protected readonly tone = statusTone;

  protected get canManage(): boolean {
    return this.session.can('production.manage');
  }

  ngOnInit(): void {
    this.load();
  }

  protected tabs(t: (key: string) => string, money: boolean): { value: string; label: string }[] {
    return [
      { value: 'waste', label: t('upcycling.orders.tabWaste') },
      { value: 'made', label: t('upcycling.orders.tabMade') },
      ...(money ? [{ value: 'money', label: t('production.of.tabMoney') }] : []),
    ];
  }

  protected load(): void {
    this.api.get<UpcyclingOrder>(`upcycling/orders/${this.ulid()}`).subscribe({
      next: (order) => {
        this.order.set(order);
        this.error.set(null);
        this.loading.set(false);
      },
      error: (error) => {
        this.error.set(error);
        this.loading.set(false);
      },
    });
  }

  /** An order still running, on sites where the user may change lots. */
  protected canUse(order: UpcyclingOrder): boolean {
    return this.canManage && !['completed', 'cancelled'].includes(order.status) && this.session.sitesFor('lots.update').length > 0;
  }

  protected share(used: string, needed: string): number {
    return Math.min(100, (Number(used) / Number(needed)) * 100);
  }

  protected compositionOf(lines: { material: string; pct: string }[]): string {
    return lines.map((line) => `${line.material} ${Number(line.pct)}%`).join(' / ');
  }

  private readonly saved = (saved: unknown): void => {
    if (saved) {
      this.load();
    }
  };

  protected edit(order: UpcyclingOrder): void {
    this.dialog.open<UpcyclingOrderDialog, UpcyclingOrder | null, UpcyclingOrder>(UpcyclingOrderDialog, { data: order }).afterClosed().subscribe((saved) => saved && this.order.set(saved));
  }

  protected use(order: UpcyclingOrder): void {
    this.dialog.open<UseLotsDialog, UpcyclingOrder, UpcyclingOrder>(UseLotsDialog, { data: order }).afterClosed().subscribe((saved) => saved && this.order.set(saved));
  }

  protected produce(order: UpcyclingOrder, lot: ProducedLot | null): void {
    this.dialog.open<ProducedLotDialog, ProducedLotDialogData, ManufacturingOrder>(ProducedLotDialog, { data: { of: asProduction(order), lot } }).afterClosed().subscribe(this.saved);
  }

  protected expense(order: UpcyclingOrder, expense: OfExpense | null): void {
    this.dialog.open<ExpenseDialog, ExpenseDialogData, ManufacturingOrder>(ExpenseDialog, { data: { of: asProduction(order), expense } }).afterClosed().subscribe(this.saved);
  }

  protected consume(order: UpcyclingOrder): void {
    this.dialog.open<ConsumptionsDialog, ManufacturingOrder, ManufacturingOrder>(ConsumptionsDialog, { data: asProduction(order) }).afterClosed().subscribe(this.saved);
  }
}
