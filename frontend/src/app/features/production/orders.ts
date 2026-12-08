import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, FormGroup, FormsModule, ReactiveFormsModule, Validators } from '@angular/forms';
import { Router } from '@angular/router';
import { TranslocoDirective } from '@jsverse/transloco';
import { firstValueFrom } from 'rxjs';
import { ButtonDirective } from 'primeng/button';
import { InputText } from 'primeng/inputtext';
import { Textarea } from 'primeng/textarea';

import { Api } from '../../core/api/api';
import { Session } from '../../core/auth/session';
import { Toast } from '../../core/feedback/toast';
import { DatePipe, LocalizedPipe, MoneyPipe, NumberPipe } from '../../core/format/pipes';
import { Column, TABLE } from '../../ui/data-table';
import { DateComponent } from '../../ui/date';
import { DIALOG_PARTS, DialogRef, Dialogs, dialogData } from '../../ui/dialog';
import { FIELD } from '../../ui/field';
import { FilterBarComponent } from '../../ui/filter-bar';
import { IconComponent } from '../../ui/icon';
import { ListStore } from '../../ui/list-store';
import { PageHeaderComponent, StatusComponent } from '../../ui/page';
import { SearchComponent } from '../../ui/search';
import { SELECT } from '../../ui/select';
import { AMOUNT, Article, CustomerOrder, DECIMAL, ManufacturingOrder, OfStatus, OrderStatus, ProductionLists, articleLabel, blankToNull, customerOrderLabel, decimal, partyLabel } from './production-data';
import { HelpComponent } from '../../ui/help';

const ORDER_STATUSES: OrderStatus[] = ['open', 'in_progress', 'completed', 'cancelled'];
const OF_STATUSES: OfStatus[] = ['planned', 'in_progress', 'completed', 'cancelled'];
const LINE_STYLES = `
  .part { display: grid; gap: var(--dw-2); } .part p { margin: 0; font-size: 13px; }
  .line { display: grid; gap: var(--dw-2); align-items: center; }
  .add { justify-self: start; }
`;
/** Colour of a status tag: done is green, running is amber, the rest is neutral. */
const tone = (status: string): string => (status === 'completed' ? 'approved' : status === 'in_progress' ? 'pending' : status === 'cancelled' ? 'rejected' : 'draft');

/** An order of a client: the articles it asks for. */
@Component({
  imports: [ReactiveFormsModule, TranslocoDirective, ButtonDirective, InputText, Textarea, ...FIELD, ...SELECT, ...DIALOG_PARTS, IconComponent, DateComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-dialog-title>{{ t(data ? 'production.orders.edit' : 'production.orders.new') }}</dw-dialog-title>
      <form [formGroup]="form" (ngSubmit)="submit()" novalidate>
        <div class="dw-dialog-body">
          <div class="dw-form">
            <dw-field [label]="t('production.orders.number')"><input pInputText formControlName="order_number" maxlength="60" required /></dw-field>
            <dw-field [label]="t('production.clients.one')">
              <dw-lookup formControlName="client" path="production/clients" [label]="partyLabel" />
            </dw-field>
            <dw-field [label]="t('production.orders.orderedOn')"><dw-date formControlName="ordered_on" /></dw-field>
            <dw-field [label]="t('production.orders.dueOn')"><dw-date formControlName="due_on" /></dw-field>
            <dw-field class="dw-span-2" [label]="t('fields.status')">
              <dw-select formControlName="status">@for (status of statuses; track status) { <dw-option [value]="status" [label]="t('production.orderStatus.' + status)" /> }</dw-select>
            </dw-field>
            <section class="dw-span-2 part">
              <h3 class="dw-h3">{{ t('production.orders.lines') }}</h3>
              @for (line of lines.controls; track line; let i = $index) {
                <div class="line" [class.priced]="money" [formGroup]="line">
                  <!-- A client order can sell any article, those made from waste included. -->
                  <dw-lookup formControlName="article" path="production/articles" [query]="{ kind: 'all' }" [label]="articleLabel" [disable]="takenBy(i)"
                    [ariaLabel]="t('production.articles.one')" [placeholder]="t('production.articles.one')" />
                  <input pInputText type="number" formControlName="quantity" min="1" [placeholder]="t('fields.quantity')" [attr.aria-label]="t('fields.quantity')" />
                  @if (money) { <input pInputText formControlName="unit_price" inputmode="decimal" [placeholder]="t('production.orders.unitPrice')" [attr.aria-label]="t('production.orders.unitPrice')" /> }
                  <button pButton text rounded severity="secondary" class="dw-icon-btn" type="button" (click)="lines.removeAt(i)" [attr.aria-label]="t('common.remove')" [title]="t('common.remove')"><dw-icon>close</dw-icon></button>
                </div>
              }
              <button pButton text type="button" class="add" (click)="addLine()"><dw-icon>add</dw-icon>{{ t('production.orders.addLine') }}</button>
              @if (money) { <p class="dw-faint">{{ t('production.orders.priceHint') }}</p> }
            </section>
            @if (money) {
              <dw-field [label]="t('production.orders.discount')"><input pInputText formControlName="discount_amount" inputmode="decimal" /><small dwHint>{{ t('production.orders.discountHint') }}</small></dw-field>
            }
            <dw-field class="dw-span-2" [label]="t('fields.notes')"><textarea pTextarea formControlName="notes" rows="2" maxlength="1000"></textarea></dw-field>
          </div>
        </div>
        <div class="dw-dialog-foot">
          <button pButton type="button" severity="secondary" outlined dwDialogClose>{{ t('common.cancel') }}</button>
          <button pButton type="submit" [disabled]="busy()">{{ t('common.save') }}</button>
        </div>
      </form>
    </ng-container>
  `,
  styles: LINE_STYLES + '.dw-dialog-body { inline-size: min(680px, 88vw); } .line { grid-template-columns: minmax(0, 1fr) 140px auto; } .line.priced { grid-template-columns: minmax(0, 1fr) 110px 150px auto; }',
})
export class OrderDialog {
  protected readonly data = dialogData<CustomerOrder | null>();
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly ref = inject(DialogRef);
  private readonly fb = inject(FormBuilder);

  protected readonly statuses = ORDER_STATUSES;
  protected readonly partyLabel = partyLabel;
  protected readonly articleLabel = articleLabel;
  protected readonly busy = signal(false);
  protected readonly money = inject(Session).can('production.finance.view');
  protected readonly lines = this.fb.array((this.data?.lines ?? []).map((line) => this.line(line.article, line.quantity, line.unit_price ? String(+line.unit_price) : '')));
  protected readonly form = this.fb.nonNullable.group({
    order_number: [this.data?.order_number ?? '', Validators.required],
    client: [this.data?.client?.ulid ?? '', Validators.required],
    ordered_on: [this.data?.ordered_on ?? ''],
    due_on: [this.data?.due_on ?? ''],
    status: [this.data?.status ?? ('open' as OrderStatus)],
    notes: [this.data?.notes ?? ''],
    discount_amount: [this.data?.discount_amount ? String(+this.data.discount_amount) : '', AMOUNT],
    lines: this.lines,
  });

  private line(article = '', quantity: number | null = null, unitPrice = ''): FormGroup {
    return this.fb.nonNullable.group({ article: [article, Validators.required], quantity: [quantity, [Validators.required, Validators.min(1)]], unit_price: [unitPrice, DECIMAL] });
  }

  protected addLine(): void {
    this.lines.push(this.line());
  }

  /** An article already on another line of the order cannot be chosen twice. */
  private readonly takers = new Map<number, (article: Article) => boolean>();
  protected takenBy(index: number): (article: Article) => boolean {
    let taker = this.takers.get(index);
    if (!taker) {
      taker = (article) => this.lines.controls.some((line, i) => i !== index && line.value.article === article.ulid);
      this.takers.set(index, taker);
    }

    return taker;
  }

  protected async submit(): Promise<void> {
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }
    this.busy.set(true);
    const value = this.form.getRawValue();
    const body = blankToNull({ ...value, discount_amount: decimal(value.discount_amount),
      lines: value.lines.map((line) => ({ article: line['article'] as string, quantity: line['quantity'] as number, unit_price: decimal(line['unit_price'] as string) })) });
    try {
      this.ref.close(await firstValueFrom(this.data ? this.api.put<CustomerOrder>(`production/orders/${this.data.ulid}`, body) : this.api.post<CustomerOrder>('production/orders', body)));
      this.toast.success('common.saved');
    } catch (error) {
      if (!this.toast.applyValidation(this.form, error)) {
        this.toast.error(error);
      }
    } finally {
      this.busy.set(false);
    }
  }
}

/** The orders of the clients. */
@Component({
  imports: [HelpComponent, TranslocoDirective, PageHeaderComponent, ...TABLE, StatusComponent, SearchComponent, FilterBarComponent, ButtonDirective, IconComponent, DatePipe, NumberPipe, MoneyPipe, ...SELECT],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-page-header [title]="t('production.orders.title')" [subtitle]="t('production.orders.subtitle')">
        @if (canManage) { <button pButton type="button" (click)="edit(null)"><dw-icon>add</dw-icon>{{ t('production.orders.new') }}</button> }
      </dw-page-header>
      <dw-help topic="productionOrders" />
      <div class="dw-panel">
        <dw-filter-bar [active]="(search() ? 1 : 0) + (status() ? 1 : 0)" (cleared)="search.set(''); status.set(''); list.reload()">
          <dw-search [placeholder]="t('production.orders.number')" [query]="search()" (queryChange)="search.set($event); list.reload()" />
          <dw-select [placeholder]="t('fields.status')" [value]="status()" (valueChange)="status.set($event); list.reload()">
            <dw-option value="" [label]="t('common.all')" />
            @for (item of statuses; track item) { <dw-option [value]="item" [label]="t('production.orderStatus.' + item)" /> }
          </dw-select>
        </dw-filter-bar>
        <dw-data-table [columns]="columns" [rows]="list.rows()" [loading]="list.loading()" [error]="list.error()" [total]="list.total()" [pageIndex]="list.page() - 1" [pageSize]="list.perPage()"
          [clickable]="true" [emptyTitle]="t('production.orders.empty')" [emptyHint]="t('production.emptyHint')" emptyIcon="receipt_long"
          (page)="list.setPage($event.pageIndex + 1, $event.pageSize)" (rowClick)="open($event)" (retry)="list.reload()">
          <ng-template dwCell="value" let-o>{{ o.order_value === null ? '—' : (o.order_value | dwMoney: o.currency_code) }}@if (o.invoiced && +o.invoiced > 0) { <div class="dw-faint">{{ t('production.finance.invoiced') }} {{ o.invoiced | dwMoney: o.currency_code }}</div> }</ng-template>
          <ng-template dwCell="number" let-o><span class="dw-mono">{{ o.order_number }}</span></ng-template>
          <ng-template dwCell="articles" let-o>@for (line of o.lines; track line.article) { <div>{{ line.quantity | dwNumber }} × {{ line.reference }} <span class="dw-faint">{{ line.name }}</span></div> } @empty { — }</ng-template>
          <ng-template dwCell="dates" let-o>{{ o.ordered_on | dwDate }}<div class="dw-faint">{{ t('production.orders.dueOn') }} {{ o.due_on | dwDate }}</div></ng-template>
          <ng-template dwCell="status" let-o><dw-status kind="accreditation" [value]="tone(o.status)" [label]="t('production.orderStatus.' + o.status)" /></ng-template>
        </dw-data-table>
      </div>
    </ng-container>
  `,
})
export class OrdersPage {
  private readonly api = inject(Api);
  private readonly dialog = inject(Dialogs);
  private readonly router = inject(Router);
  private readonly session = inject(Session);

  protected get canManage(): boolean {
    return this.session.canEditProduction();
  }
  protected readonly statuses = ORDER_STATUSES;
  protected readonly tone = tone;
  protected readonly search = signal('');
  protected readonly status = signal('');
  protected readonly list = new ListStore<CustomerOrder>((query) => this.api.list<CustomerOrder>('production/orders', { ...query, search: this.search(), status: this.status() }));
  protected readonly columns: Column<CustomerOrder>[] = [
    { key: 'number', header: 'production.orders.number', width: '160px' },
    { key: 'client', header: 'production.clients.one', value: (o) => o.client?.name ?? '—' },
    { key: 'articles', header: 'production.articles.title', hideBelow: 900 },
    { key: 'dates', header: 'production.orders.orderedOn', hideBelow: 700 },
    { key: 'ofs', header: 'production.of.short', align: 'end', value: (o) => o.manufacturing_orders || '—', hideBelow: 1100 },
    ...(this.session.can('production.finance.view') ? [{ key: 'value', header: 'production.finance.orderValue', align: 'end' as const, hideBelow: 900 }] : []),
    { key: 'status', header: 'fields.status' },
  ];

  /** The page of the order: its articles and prices, its OFs, its invoices. */
  protected open(order: CustomerOrder): void {
    void this.router.navigate(['/production/orders', order.ulid]);
  }

  protected edit(order: CustomerOrder | null): void {
    this.dialog.open<OrderDialog, CustomerOrder | null, CustomerOrder>(OrderDialog, { data: order }).afterClosed().subscribe((saved) => saved && this.open(saved));
  }
}

/**
 * A manufacturing order: the article and quantity, the stages it goes through — each on its own site, since an OF
 * can be cut in one place and sewn in another — and what it really consumed, next to what was expected.
 */
@Component({
  imports: [ReactiveFormsModule, TranslocoDirective, LocalizedPipe, ButtonDirective, InputText, Textarea, ...FIELD, ...SELECT, ...DIALOG_PARTS, IconComponent, DateComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-dialog-title>{{ t(data ? 'production.of.edit' : 'production.of.new') }}</dw-dialog-title>
      <form [formGroup]="form" (ngSubmit)="submit()" novalidate>
        <div class="dw-dialog-body">
          <div class="dw-form">
            <dw-field [label]="t('production.of.number')"><input pInputText formControlName="order_number" maxlength="60" required /></dw-field>
            <dw-field [label]="t('fields.status')">
              <dw-select formControlName="status">@for (status of statuses; track status) { <dw-option [value]="status" [label]="t('production.ofStatus.' + status)" /> }</dw-select>
            </dw-field>
            <dw-field [label]="t('production.orders.one')">
              <dw-lookup formControlName="customer_order" path="production/orders" [label]="orderLabel" [placeholder]="t('production.of.noOrder')" clearable
                (picked)="pickOrder($event)" />
            </dw-field>
            <dw-field [label]="t('production.articles.one')">
              <!-- For an order, only the articles of that order; otherwise any article. -->
              <dw-lookup formControlName="article" path="production/articles" [query]="articleQuery()" [label]="articleLabel" />
            </dw-field>
            <dw-field [label]="t('production.of.planned')">
              <input pInputText type="number" formControlName="quantity_planned" min="1" required [readonly]="sized" />
              @if (sized) { <small dwHint>{{ t('production.sizes.totalFromOf') }}</small> }
            </dw-field>
            <dw-field [label]="t('production.of.produced')"><input pInputText type="number" formControlName="quantity_produced" min="0" /><small dwHint>{{ t('production.of.producedHint') }}</small></dw-field>
            <dw-field [label]="t('production.of.startedOn')"><dw-date formControlName="started_on" /></dw-field>
            <dw-field [label]="t('production.of.finishedOn')"><dw-date formControlName="finished_on" [min]="form.controls.started_on.value || null" /></dw-field>

            <section class="dw-span-2 part">
              <h3 class="dw-h3">{{ t('production.of.steps') }}</h3>
              <p class="dw-muted">{{ t('production.of.stepsHint') }}</p>
              @for (line of steps.controls; track line; let i = $index) {
                <div class="line step" [formGroup]="line">
                  <dw-select formControlName="step" [ariaLabel]="t('production.of.step')" [placeholder]="t('production.of.step')">
                    @for (step of stepOptions(); track step.code) { <dw-option [value]="step.code" [label]="step.name | dwLocalized" [disabled]="stepTaken(step.code, i)" /> }
                  </dw-select>
                  <dw-select formControlName="site" [ariaLabel]="t('fields.site')" [placeholder]="t('fields.site')">
                    @for (site of sites; track site.ulid) { <dw-option [value]="site.ulid" [label]="site.name" /> }
                  </dw-select>
                  <input pInputText type="number" formControlName="pieces_done" min="0" [placeholder]="t('production.of.piecesDone')" [attr.aria-label]="t('production.of.piecesDone')" />
                  <button pButton text rounded severity="secondary" class="dw-icon-btn" type="button" (click)="steps.removeAt(i)" [attr.aria-label]="t('common.remove')" [title]="t('common.remove')"><dw-icon>close</dw-icon></button>
                </div>
              }
              <button pButton text type="button" class="add" (click)="addStep()"><dw-icon>add</dw-icon>{{ t('production.of.addStep') }}</button>
            </section>

            <dw-field class="dw-span-2" [label]="t('fields.notes')"><textarea pTextarea formControlName="notes" rows="2" maxlength="1000"></textarea></dw-field>
          </div>
        </div>
        <div class="dw-dialog-foot">
          <button pButton type="button" severity="secondary" outlined dwDialogClose>{{ t('common.cancel') }}</button>
          <button pButton type="submit" [disabled]="busy()">{{ t('common.save') }}</button>
        </div>
      </form>
    </ng-container>
  `,
  styles: LINE_STYLES + `
    .dw-dialog-body { inline-size: min(760px, 90vw); }
    .line.step { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 150px auto; }
    .sizes { display: flex; flex-wrap: wrap; gap: var(--dw-2); }
    .size { display: grid; gap: 4px; inline-size: 84px; font-size: 13px; font-weight: 600; text-align: center; }
    .size input { inline-size: 100%; min-inline-size: 0; box-sizing: border-box; text-align: center; }
    @media (max-width: 640px) { .line.step { grid-template-columns: minmax(0, 1fr) auto; } }
  `,
})
export class ManufacturingOrderDialog {
  protected readonly data = dialogData<ManufacturingOrder | null>();
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly ref = inject(DialogRef);
  private readonly fb = inject(FormBuilder);
  private readonly lists = inject(ProductionLists);

  protected readonly statuses = OF_STATUSES;
  protected readonly sites = inject(Session).sitesFor('sites.view');
  protected readonly orderLabel = customerOrderLabel;
  protected readonly articleLabel = articleLabel;
  private readonly order = signal<CustomerOrder | null>(null);
  protected readonly stepOptions = toSignal(this.lists.steps(), { initialValue: [] });
  /** An OF with pieces by size plans their total: its sizes are changed on its page. */
  protected readonly sized = (this.data?.sizes ?? []).some((line) => line.quantity > 0);
  protected readonly busy = signal(false);
  protected readonly steps = this.fb.array((this.data?.steps ?? []).map((line) => this.step(line.step, line.site, line.pieces_done)));
  protected readonly form = this.fb.nonNullable.group({
    order_number: [this.data?.order_number ?? '', Validators.required],
    status: [this.data?.status ?? ('planned' as OfStatus)],
    customer_order: [this.data?.customer_order?.ulid ?? ''],
    article: [this.data?.article.ulid ?? '', Validators.required],
    quantity_planned: [this.data?.quantity_planned ?? (null as number | null), [Validators.required, Validators.min(1)]],
    quantity_produced: [this.data?.quantity_produced ?? (null as number | null), Validators.min(0)],
    started_on: [this.data?.started_on ?? ''],
    finished_on: [this.data?.finished_on ?? ''],
    notes: [this.data?.notes ?? ''],
    steps: this.steps,
  });
  /** For an order, only the articles of that order; otherwise any article. */
  protected readonly articleQuery = computed(() => {
    const order = this.order();

    return order ? { kind: 'all', ids: order.lines.map((line) => line.article) } : {};
  });

  private step(step = '', site = '', pieces: number | null = null): FormGroup {
    return this.fb.nonNullable.group({ step: [step, Validators.required], site: [site || (this.sites[0]?.ulid ?? ''), Validators.required], pieces_done: [pieces, Validators.min(0)] });
  }

  protected addStep(): void {
    this.steps.push(this.step());
  }

  protected stepTaken(code: string, index: number): boolean {
    return this.steps.controls.some((line, i) => i !== index && line.value.step === code);
  }

  /** The article must be one of the chosen order: when the user changes the order, a choice that no longer fits is cleared. */
  protected pickOrder(order: CustomerOrder | null): void {
    this.order.set(order);
    if (order && !order.lines.some((line) => line.article === this.form.controls.article.value)) {
      this.form.controls.article.setValue('');
    }
  }

  protected async submit(): Promise<void> {
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }
    this.busy.set(true);
    const value = this.form.getRawValue();
    const body = blankToNull({
      ...value,
      steps: value.steps.map((line) => blankToNull(line)),
    });
    try {
      this.ref.close(await firstValueFrom(this.data ? this.api.put<ManufacturingOrder>(`production/manufacturing-orders/${this.data.ulid}`, body) : this.api.post<ManufacturingOrder>('production/manufacturing-orders', body)));
      this.toast.success('common.saved');
    } catch (error) {
      if (!this.toast.applyValidation(this.form, error)) {
        this.toast.error(error);
      }
    } finally {
      this.busy.set(false);
    }
  }
}

/** The manufacturing orders (OF), with where each one stands. */
@Component({
  imports: [HelpComponent, TranslocoDirective, FormsModule, PageHeaderComponent, ...TABLE, StatusComponent, SearchComponent, FilterBarComponent, DateComponent, ButtonDirective, IconComponent, DatePipe, NumberPipe, LocalizedPipe, ...SELECT],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-page-header [title]="t('production.of.title')" [subtitle]="t('production.of.subtitle')">
        @if (canManage) { <button pButton type="button" (click)="edit(null)"><dw-icon>add</dw-icon>{{ t('production.of.new') }}</button> }
      </dw-page-header>
      <dw-help topic="manufacturingOrders" />
      <div class="dw-panel">
        <dw-filter-bar [active]="(search() ? 1 : 0) + (article() ? 1 : 0) + (status() ? 1 : 0) + (site() ? 1 : 0) + (from() ? 1 : 0) + (to() ? 1 : 0)" (cleared)="clear()">
          <dw-search [placeholder]="t('production.of.number')" [query]="search()" (queryChange)="search.set($event); list.reload()" />
          <dw-lookup path="production/articles" [label]="articleLabel" [placeholder]="t('production.articles.one')" clearable [value]="article() || null" (valueChange)="article.set($event ?? ''); list.reload()" />
          <dw-date [placeholder]="t('production.of.startedFrom')" [ngModel]="from()" (ngModelChange)="from.set($event || ''); list.reload()" />
          <dw-date [placeholder]="t('production.of.startedTo')" [ngModel]="to()" (ngModelChange)="to.set($event || ''); list.reload()" />
          <dw-select [placeholder]="t('fields.status')" [value]="status()" (valueChange)="status.set($event); list.reload()">
            <dw-option value="" [label]="t('common.all')" />
            @for (item of statuses; track item) { <dw-option [value]="item" [label]="t('production.ofStatus.' + item)" /> }
          </dw-select>
          @if (sites.length > 1) {
            <dw-select [placeholder]="t('fields.site')" [value]="site()" (valueChange)="site.set($event); list.reload()">
              <dw-option value="" [label]="t('common.allSites')" />
              @for (item of sites; track item.ulid) { <dw-option [value]="item.ulid" [label]="item.name" /> }
            </dw-select>
          }
        </dw-filter-bar>
        <dw-data-table [columns]="columns" [rows]="list.rows()" [loading]="list.loading()" [error]="list.error()" [total]="list.total()" [pageIndex]="list.page() - 1" [pageSize]="list.perPage()"
          [clickable]="true" [emptyTitle]="t('production.of.empty')" [emptyHint]="t('production.emptyHint')" emptyIcon="precision_manufacturing"
          (page)="list.setPage($event.pageIndex + 1, $event.pageSize)" (rowClick)="open($event)" (retry)="list.reload()">
          <ng-template dwCell="number" let-of><span class="dw-mono num">{{ of.order_number }}</span>@if (of.customer_order) { <div class="dw-faint sub">{{ t('production.orders.one') }} <span class="dw-mono">{{ of.customer_order.order_number }}</span></div> }</ng-template>
          <ng-template dwCell="article" let-of><span class="art">{{ of.article.reference }}</span>@if (of.article.name !== of.article.reference) { <div class="dw-faint sub">{{ of.article.name }}</div> }</ng-template>
          <ng-template dwCell="quantity" let-of>
            <div class="made"><span><strong>{{ of.quantity_produced === null ? '—' : (of.quantity_produced | dwNumber) }}</strong><span class="dw-faint"> / {{ of.quantity_planned | dwNumber }}</span></span>
              @if (of.quantity_produced !== null && of.quantity_planned > 0) { <span class="track"><span [style.inline-size.%]="made(of)"></span></span> }</div></ng-template>
          <ng-template dwCell="steps" let-of>@if (of.steps.length === 0) { <span class="dw-faint">—</span> } @else {
            <div class="chain">@for (step of of.steps; track step.step; let last = $last) { <span>{{ step.name | dwLocalized }}</span>@if (!last) { <dw-icon>chevron_right</dw-icon> } }</div>
            <div class="dw-faint sub">{{ sitesOf(of) }}</div> }</ng-template>
          <ng-template dwCell="dates" let-of>{{ of.started_on | dwDate }}@if (of.finished_on) { <div class="dw-faint">→ {{ of.finished_on | dwDate }}</div> }</ng-template>
          <ng-template dwCell="status" let-of><dw-status kind="accreditation" [value]="tone(of.status)" [label]="t('production.ofStatus.' + of.status)" /></ng-template>
        </dw-data-table>
      </div>
    </ng-container>
  `,
  styles: `
    .num { font-weight: 600; } .art { font-weight: 560; } .sub { margin-block-start: 2px; font-size: 12.5px; }
    .made { display: grid; justify-items: end; gap: 6px; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .track { display: block; inline-size: 96px; block-size: 4px; border-radius: 2px; background: var(--dw-surface-3, var(--dw-line-soft)); overflow: hidden; }
    .track span { display: block; block-size: 100%; border-radius: 2px; background: var(--dw-primary); }
    .chain { display: flex; flex-wrap: wrap; align-items: center; gap: 2px; } .chain dw-icon { font-size: 16px; color: var(--dw-ink-3); }
  `,
})
export class ManufacturingOrdersPage {
  private readonly api = inject(Api);
  private readonly dialog = inject(Dialogs);
  private readonly router = inject(Router);
  private readonly session = inject(Session);

  protected get canManage(): boolean {
    return this.session.canEditProduction();
  }
  protected readonly statuses = OF_STATUSES;
  protected readonly sites = this.session.sitesFor('sites.view');
  protected readonly tone = tone;
  protected readonly search = signal('');
  protected readonly status = signal('');
  protected readonly site = signal('');
  protected readonly article = signal('');
  protected readonly from = signal('');
  protected readonly to = signal('');
  protected readonly articleLabel = articleLabel;
  protected readonly list = new ListStore<ManufacturingOrder>((query) => this.api.list<ManufacturingOrder>('production/manufacturing-orders',
    { ...query, search: this.search(), status: this.status(), site: this.site(), article: this.article(), from: this.from(), to: this.to() }));
  protected readonly columns: Column<ManufacturingOrder>[] = [
    { key: 'number', header: 'production.of.number', width: '170px' },
    { key: 'article', header: 'production.articles.one' },
    { key: 'client', header: 'production.clients.one', value: (of) => of.client?.name ?? '—', hideBelow: 900 },
    { key: 'quantity', header: 'production.of.producedPlanned', align: 'end', hideBelow: 700 },
    { key: 'steps', header: 'production.of.steps', hideBelow: 1100 },
    { key: 'dates', header: 'production.of.startedOn', hideBelow: 1100 },
    { key: 'status', header: 'fields.status' },
  ];

  protected clear(): void {
    for (const filter of [this.search, this.article, this.status, this.site, this.from, this.to]) filter.set('');
    this.list.reload();
  }

  /** How far the OF is: pieces made against planned, capped at the full bar. */
  protected made(of: ManufacturingOrder): number {
    return Math.min(100, ((of.quantity_produced ?? 0) / of.quantity_planned) * 100);
  }

  /** Where its steps are made, each site once. */
  protected sitesOf(of: ManufacturingOrder): string {
    return [...new Set(of.steps.map((step) => step.site_name))].join(' · ');
  }

  /** The page of the OF: what it consumed, made, wasted, cost and is worth. */
  protected open(of: ManufacturingOrder): void {
    void this.router.navigate(['/production/manufacturing-orders', of.ulid]);
  }

  /** A new OF opens on its own page, where consumption, produced lots and expenses are recorded. */
  protected edit(row: ManufacturingOrder | null): void {
    this.dialog.open<ManufacturingOrderDialog, ManufacturingOrder | null, ManufacturingOrder>(ManufacturingOrderDialog, { data: row }).afterClosed().subscribe((saved) => saved && this.open(saved));
  }
}
