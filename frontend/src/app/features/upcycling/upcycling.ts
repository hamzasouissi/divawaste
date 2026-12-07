import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormArray, FormBuilder, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { Router } from '@angular/router';
import { TranslocoDirective } from '@jsverse/transloco';
import { catchError, firstValueFrom, map, of } from 'rxjs';
import { ButtonDirective } from 'primeng/button';
import { InputText } from 'primeng/inputtext';
import { Textarea } from 'primeng/textarea';

import { Api } from '../../core/api/api';
import { Session } from '../../core/auth/session';
import { ReferenceData } from '../../core/data/reference';
import { Toast } from '../../core/feedback/toast';
import { DatePipe, KgPipe, MoneyPipe, NumberPipe } from '../../core/format/pipes';
import { Column, TABLE } from '../../ui/data-table';
import { DateComponent } from '../../ui/date';
import { DIALOG_PARTS, DialogRef, Dialogs, dialogData } from '../../ui/dialog';
import { FIELD } from '../../ui/field';
import { FilterBarComponent } from '../../ui/filter-bar';
import { IconComponent } from '../../ui/icon';
import { ListStore } from '../../ui/list-store';
import { KpiComponent, PageHeaderComponent, StatusComponent } from '../../ui/page';
import { SearchComponent } from '../../ui/search';
import { SELECT } from '../../ui/select';
import { StateComponent } from '../../ui/state';
import { DECIMAL, OfStatus, ProductionLists, RawMaterial, blankToNull, decimal, statusTone } from '../production/production-data';
import { UpcycledArticle, UpcyclingOrder, UpcyclingStats } from './upcycling-data';

const STATUSES: OfStatus[] = ['planned', 'in_progress', 'completed', 'cancelled'];
const LINE_STYLES = `
  .part { display: grid; gap: var(--dw-2); } .part p { margin: 0; font-size: 13px; }
  .line { display: grid; gap: var(--dw-2); align-items: center; grid-template-columns: minmax(0, 1fr) 150px auto; }
  .add { justify-self: start; }
  @media (max-width: 640px) { .line { grid-template-columns: minmax(0, 1fr) 110px auto; } }
`;

/**
 * An upcycled article: what one piece takes of each waste type, in kg (0.4 kg of cotton offcuts for a tote bag), and the
 * other materials it needs beside (a zip, a label), in their unit.
 */
@Component({
  imports: [ReactiveFormsModule, TranslocoDirective, ButtonDirective, InputText, Textarea, ...FIELD, ...SELECT, ...DIALOG_PARTS, IconComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-dialog-title>{{ t(data ? 'upcycling.articles.edit' : 'upcycling.articles.new') }}</dw-dialog-title>
      <form [formGroup]="form" (ngSubmit)="submit()" novalidate>
        <div class="dw-dialog-body">
          <div class="dw-form">
            <dw-field [label]="t('production.reference')"><input pInputText formControlName="reference" maxlength="60" required /></dw-field>
            <dw-field [label]="t('production.articles.family')"><input pInputText formControlName="family" maxlength="80" /></dw-field>
            <dw-field class="dw-span-2" [label]="t('production.designation')"><input pInputText formControlName="name" maxlength="191" required /></dw-field>
            <dw-field [label]="t('production.clients.one')">
              <dw-select formControlName="client"><dw-option value="" label="—" />@for (client of clients(); track client.ulid) { <dw-option [value]="client.ulid" [label]="client.name" /> }</dw-select>
            </dw-field>

            <section class="dw-span-2 part">
              <h3 class="dw-h3">{{ t('upcycling.articles.inputs') }}</h3>
              <p class="dw-muted">{{ t('upcycling.articles.inputsHint') }}</p>
              @for (line of inputs.controls; track line; let i = $index) {
                <div class="line" [formGroup]="line">
                  <dw-select formControlName="waste_type" [ariaLabel]="t('fields.wasteType')" [placeholder]="t('fields.wasteType')">
                    @for (type of types(); track type.ulid) { <dw-option [value]="type.ulid" [label]="type.code + ' — ' + type.name" [disabled]="taken(inputs, 'waste_type', type.ulid, i)" /> }
                  </dw-select>
                  <input pInputText formControlName="kg_per_piece" inputmode="decimal" [placeholder]="t('upcycling.articles.kgPerPiece')" [attr.aria-label]="t('upcycling.articles.kgPerPiece')" />
                  <button pButton text rounded severity="secondary" class="dw-icon-btn" type="button" (click)="inputs.removeAt(i)" [disabled]="inputs.length === 1" [attr.aria-label]="t('common.remove')" [title]="t('common.remove')"><dw-icon>close</dw-icon></button>
                </div>
              }
              <button pButton text type="button" class="add" (click)="inputs.push(input())"><dw-icon>add</dw-icon>{{ t('upcycling.articles.addInput') }}</button>
            </section>

            <section class="dw-span-2 part">
              <h3 class="dw-h3">{{ t('upcycling.articles.materials') }}</h3>
              <p class="dw-muted">{{ t('upcycling.articles.materialsHint') }}</p>
              @for (line of materials.controls; track line; let i = $index) {
                <div class="line" [formGroup]="line">
                  <dw-select formControlName="material" [ariaLabel]="t('production.materials.one')" [placeholder]="t('production.materials.one')">
                    @for (material of materialOptions(); track material.ulid) { <dw-option [value]="material.ulid" [label]="material.reference + ' — ' + material.name" [disabled]="taken(materials, 'material', material.ulid, i)" /> }
                  </dw-select>
                  <input pInputText formControlName="quantity_per_piece" inputmode="decimal" [placeholder]="t('production.articles.perPiece')" [attr.aria-label]="t('production.articles.perPiece')" />
                  <button pButton text rounded severity="secondary" class="dw-icon-btn" type="button" (click)="materials.removeAt(i)" [attr.aria-label]="t('common.remove')" [title]="t('common.remove')"><dw-icon>close</dw-icon></button>
                </div>
              }
              <button pButton text type="button" class="add" (click)="materials.push(material())"><dw-icon>add</dw-icon>{{ t('upcycling.articles.addMaterial') }}</button>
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
  styles: LINE_STYLES + '.dw-dialog-body { inline-size: min(720px, 90vw); }',
})
export class UpcycledArticleDialog {
  protected readonly data = dialogData<UpcycledArticle | null>();
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly ref = inject(DialogRef);
  private readonly fb = inject(FormBuilder);
  private readonly lists = inject(ProductionLists);

  protected readonly clients = toSignal(this.lists.clients(), { initialValue: [] });
  protected readonly types = toSignal(inject(ReferenceData).wasteTypes().pipe(map((types) => types.filter((type) => type.is_active && !type.is_hazardous))), { initialValue: [] });
  protected readonly materialOptions = toSignal(this.lists.materials().pipe(catchError(() => of([] as RawMaterial[]))), { initialValue: [] as RawMaterial[] });
  protected readonly busy = signal(false);
  protected readonly inputs = this.fb.array((this.data?.inputs ?? [null]).map((line) => this.input(line?.waste_type ?? '', line ? String(+line.kg_per_piece) : '')));
  protected readonly materials = this.fb.array((this.data?.materials ?? []).map((line) => this.material(line.material, String(+line.quantity_per_piece))));
  protected readonly form = this.fb.nonNullable.group({
    reference: [this.data?.reference ?? '', Validators.required],
    name: [this.data?.name ?? '', Validators.required],
    family: [this.data?.family ?? ''],
    client: [this.data?.client?.ulid ?? ''],
    notes: [this.data?.notes ?? ''],
    inputs: this.inputs,
    materials: this.materials,
  });

  protected input(type = '', kg = ''): FormGroup {
    return this.fb.nonNullable.group({ waste_type: [type, Validators.required], kg_per_piece: [kg, [Validators.required, DECIMAL]] });
  }

  protected material(material = '', quantity = ''): FormGroup {
    return this.fb.nonNullable.group({ material: [material, Validators.required], quantity_per_piece: [quantity, [Validators.required, DECIMAL]] });
  }

  /** A waste type or material already on another line is not offered twice. */
  protected taken(lines: FormArray, key: string, value: string, index: number): boolean {
    return lines.controls.some((line, i) => i !== index && line.value[key] === value);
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
      inputs: value.inputs.map((line: Record<string, string>) => ({ waste_type: line['waste_type'], kg_per_piece: decimal(line['kg_per_piece']) })),
      materials: value.materials.map((line: Record<string, string>) => ({ material: line['material'], quantity_per_piece: decimal(line['quantity_per_piece']) })),
    });
    try {
      this.ref.close(await firstValueFrom(this.data ? this.api.put<UpcycledArticle>(`upcycling/articles/${this.data.ulid}`, body) : this.api.post<UpcycledArticle>('upcycling/articles', body)));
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

/** The articles the company makes out of its waste, with what one piece takes. */
@Component({
  imports: [TranslocoDirective, PageHeaderComponent, ...TABLE, SearchComponent, FilterBarComponent, ButtonDirective, IconComponent, NumberPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-page-header [title]="t('upcycling.articles.title')" [subtitle]="t('upcycling.articles.subtitle')">
        @if (canManage) { <button pButton type="button" (click)="edit(null)"><dw-icon>add</dw-icon>{{ t('upcycling.articles.new') }}</button> }
      </dw-page-header>
      <div class="dw-panel">
        <dw-filter-bar [active]="search() ? 1 : 0" (cleared)="search.set(''); list.reload()">
          <dw-search [placeholder]="t('production.reference')" [query]="search()" (queryChange)="search.set($event); list.reload()" />
        </dw-filter-bar>
        <dw-data-table [columns]="columns" [rows]="list.rows()" [loading]="list.loading()" [error]="list.error()" [total]="list.total()" [pageIndex]="list.page() - 1" [pageSize]="list.perPage()"
          [clickable]="canManage" [emptyTitle]="t('upcycling.articles.empty')" [emptyHint]="t('upcycling.articles.emptyHint')" emptyIcon="recycling"
          (page)="list.setPage($event.pageIndex + 1, $event.pageSize)" (rowClick)="edit($event)" (retry)="list.reload()">
          <ng-template dwCell="article" let-a><span class="art">{{ a.reference }}</span>@if (a.name !== a.reference) { <div class="dw-faint sub">{{ a.name }}</div> }</ng-template>
          <ng-template dwCell="recipe" let-a>
            <div class="recipe">@for (line of a.inputs; track line.waste_type) { <span class="chip"><b>{{ line.code }}</b> {{ +line.kg_per_piece | dwNumber: 3 }} kg</span> }</div>
            @if (a.materials.length > 0) { <div class="dw-faint sub">{{ t('upcycling.articles.plusMaterials', { count: a.materials.length }) }}</div> }
          </ng-template>
          <ng-template dwCell="kg" let-a><strong>{{ +a.waste_kg_per_piece | dwNumber: 3 }} kg</strong></ng-template>
        </dw-data-table>
      </div>
    </ng-container>
  `,
  styles: `
    .art { font-weight: 560; } .sub { margin-block-start: 2px; font-size: 12.5px; }
    .recipe { display: flex; flex-wrap: wrap; gap: 6px; }
    .chip { padding: 2px 8px; border-radius: 999px; background: var(--dw-surface-3, var(--dw-line-soft)); font-size: 12.5px; white-space: nowrap; font-variant-numeric: tabular-nums; }
  `,
})
export class UpcycledArticlesPage {
  private readonly api = inject(Api);
  private readonly dialog = inject(Dialogs);
  private readonly session = inject(Session);

  protected get canManage(): boolean {
    return this.session.can('production.manage');
  }
  protected readonly search = signal('');
  protected readonly list = new ListStore<UpcycledArticle>((query) => this.api.list<UpcycledArticle>('upcycling/articles', { ...query, search: this.search() }));
  protected readonly columns: Column<UpcycledArticle>[] = [
    { key: 'article', header: 'production.articles.one' },
    { key: 'recipe', header: 'upcycling.articles.inputs' },
    { key: 'kg', header: 'upcycling.articles.kgPerPiece', align: 'end', width: '150px' },
    { key: 'client', header: 'production.clients.one', value: (a) => a.client?.name ?? '—', hideBelow: 900 },
    { key: 'orders', header: 'upcycling.orders.title', value: (a) => String(a.orders), align: 'end', width: '120px', hideBelow: 700 },
  ];

  protected edit(row: UpcycledArticle | null): void {
    if (!this.canManage) {
      return;
    }
    this.dialog.open<UpcycledArticleDialog, UpcycledArticle | null, UpcycledArticle>(UpcycledArticleDialog, { data: row }).afterClosed().subscribe((saved) => saved && this.list.reload());
  }
}

/** An upcycling order: an upcycled article to make, how many, and for which client order. */
@Component({
  imports: [ReactiveFormsModule, TranslocoDirective, ButtonDirective, InputText, Textarea, ...FIELD, ...SELECT, ...DIALOG_PARTS, DateComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-dialog-title>{{ t(data ? 'upcycling.orders.edit' : 'upcycling.orders.new') }}</dw-dialog-title>
      <form [formGroup]="form" (ngSubmit)="submit()" novalidate>
        <div class="dw-dialog-body">
          @if (articles().length === 0 && !data) { <p class="dw-muted none">{{ t('upcycling.orders.noArticle') }}</p> }
          <div class="dw-form">
            <dw-field [label]="t('upcycling.orders.number')"><input pInputText formControlName="order_number" maxlength="60" required /></dw-field>
            <dw-field [label]="t('fields.status')">
              <dw-select formControlName="status">@for (status of statuses; track status) { <dw-option [value]="status" [label]="t('production.ofStatus.' + status)" /> }</dw-select>
            </dw-field>
            <dw-field class="dw-span-2" [label]="t('upcycling.articles.one')">
              <dw-select formControlName="article" required>
                @for (article of articles(); track article.ulid) { <dw-option [value]="article.ulid" [label]="article.reference + ' — ' + article.name" /> }
              </dw-select>
            </dw-field>
            <dw-field [label]="t('production.of.planned')">
              <input pInputText type="number" formControlName="quantity_planned" min="1" required />
              @if (needed(); as kg) { <small dwHint>{{ t('upcycling.orders.needsHint', { kg }) }}</small> }
            </dw-field>
            <dw-field [label]="t('production.orders.one')">
              <dw-select formControlName="customer_order">
                <dw-option value="" [label]="t('production.of.noOrder')" />
                @for (order of orders(); track order.ulid) { <dw-option [value]="order.ulid" [label]="order.order_number + ' — ' + (order.client?.name ?? '')" /> }
              </dw-select>
            </dw-field>
            <dw-field [label]="t('production.of.startedOn')"><dw-date formControlName="started_on" /></dw-field>
            <dw-field [label]="t('production.of.finishedOn')"><dw-date formControlName="finished_on" [min]="form.controls.started_on.value || null" /></dw-field>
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
  styles: '.dw-dialog-body { inline-size: min(680px, 90vw); } .none { margin: 0 0 var(--dw-3); }',
})
export class UpcyclingOrderDialog {
  protected readonly data = dialogData<UpcyclingOrder | null>();
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly ref = inject(DialogRef);

  protected readonly statuses = STATUSES;
  protected readonly articles = toSignal(this.api.all<UpcycledArticle>('upcycling/articles').pipe(catchError(() => of([] as UpcycledArticle[]))), { initialValue: [] as UpcycledArticle[] });
  protected readonly orders = toSignal(inject(ProductionLists).orders(), { initialValue: [] });
  protected readonly busy = signal(false);
  protected readonly form = inject(FormBuilder).nonNullable.group({
    order_number: [this.data?.order_number ?? '', Validators.required],
    status: [this.data?.status ?? ('planned' as OfStatus)],
    article: [this.data?.article?.ulid ?? '', Validators.required],
    quantity_planned: [this.data?.quantity_planned ?? (null as number | null), [Validators.required, Validators.min(1)]],
    customer_order: [this.data?.customer_order?.ulid ?? ''],
    started_on: [this.data?.started_on ?? ''],
    finished_on: [this.data?.finished_on ?? ''],
    notes: [this.data?.notes ?? ''],
  });
  private readonly value = toSignal(this.form.valueChanges, { initialValue: this.form.getRawValue() });
  /** What the planned pieces take of waste, from the article chosen: shown as it is typed. */
  protected readonly needed = computed(() => {
    const article = this.articles().find((item) => item.ulid === this.value().article);
    const pieces = Number(this.value().quantity_planned);

    return article && pieces > 0 ? (Math.round(pieces * Number(article.waste_kg_per_piece) * 1000) / 1000).toLocaleString() : null;
  });

  protected async submit(): Promise<void> {
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }
    this.busy.set(true);
    const body = blankToNull(this.form.getRawValue());
    try {
      this.ref.close(await firstValueFrom(this.data ? this.api.put<UpcyclingOrder>(`upcycling/orders/${this.data.ulid}`, body) : this.api.post<UpcyclingOrder>('upcycling/orders', body)));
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

/** The upcycling orders, with the waste each one used against what it needs. */
@Component({
  imports: [TranslocoDirective, PageHeaderComponent, ...TABLE, StatusComponent, SearchComponent, FilterBarComponent, ButtonDirective, IconComponent, DatePipe, NumberPipe, ...SELECT],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-page-header [title]="t('upcycling.orders.title')" [subtitle]="t('upcycling.orders.subtitle')">
        @if (canManage) { <button pButton type="button" (click)="create()"><dw-icon>add</dw-icon>{{ t('upcycling.orders.new') }}</button> }
      </dw-page-header>
      <div class="dw-panel">
        <dw-filter-bar [active]="(search() ? 1 : 0) + (status() ? 1 : 0)" (cleared)="search.set(''); status.set(''); list.reload()">
          <dw-search [placeholder]="t('upcycling.orders.number')" [query]="search()" (queryChange)="search.set($event); list.reload()" />
          <dw-select [placeholder]="t('fields.status')" [value]="status()" (valueChange)="status.set($event); list.reload()">
            <dw-option value="" [label]="t('common.all')" />
            @for (item of statuses; track item) { <dw-option [value]="item" [label]="t('production.ofStatus.' + item)" /> }
          </dw-select>
        </dw-filter-bar>
        <dw-data-table [columns]="columns" [rows]="list.rows()" [loading]="list.loading()" [error]="list.error()" [total]="list.total()" [pageIndex]="list.page() - 1" [pageSize]="list.perPage()"
          [clickable]="true" [emptyTitle]="t('upcycling.orders.empty')" [emptyHint]="t('upcycling.orders.emptyHint')" emptyIcon="recycling"
          (page)="list.setPage($event.pageIndex + 1, $event.pageSize)" (rowClick)="open($event)" (retry)="list.reload()">
          <ng-template dwCell="number" let-o><span class="dw-mono num">{{ o.order_number }}</span>@if (o.customer_order) { <div class="dw-faint sub">{{ t('production.orders.one') }} <span class="dw-mono">{{ o.customer_order.order_number }}</span></div> }</ng-template>
          <ng-template dwCell="article" let-o>@if (o.article) { <span class="art">{{ o.article.reference }}</span><div class="dw-faint sub">{{ o.article.name }}</div> }</ng-template>
          <ng-template dwCell="waste" let-o>
            <div class="made"><span><strong>{{ +o.used_kg | dwNumber: 1 }}</strong>@if (o.needed_kg !== null) { <span class="dw-faint"> / {{ +o.needed_kg | dwNumber: 1 }}</span> } kg</span>
              @if (o.needed_kg !== null && +o.needed_kg > 0) { <span class="track"><span [style.inline-size.%]="share(o)"></span></span> }</div>
          </ng-template>
          <ng-template dwCell="pieces" let-o><strong>{{ o.quantity_produced === null ? '—' : (o.quantity_produced | dwNumber) }}</strong><span class="dw-faint"> / {{ o.quantity_planned | dwNumber }}</span></ng-template>
          <ng-template dwCell="dates" let-o>{{ o.started_on | dwDate }}@if (o.finished_on) { <div class="dw-faint">→ {{ o.finished_on | dwDate }}</div> }</ng-template>
          <ng-template dwCell="status" let-o><dw-status kind="accreditation" [value]="tone(o.status)" [label]="t('production.ofStatus.' + o.status)" /></ng-template>
        </dw-data-table>
      </div>
    </ng-container>
  `,
  styles: `
    .num { font-weight: 600; } .art { font-weight: 560; } .sub { margin-block-start: 2px; font-size: 12.5px; }
    .made { display: grid; justify-items: end; gap: 6px; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .track { display: block; inline-size: 96px; block-size: 4px; border-radius: 2px; background: var(--dw-surface-3, var(--dw-line-soft)); overflow: hidden; }
    .track span { display: block; block-size: 100%; border-radius: 2px; background: var(--dw-success, var(--dw-primary)); }
  `,
})
export class UpcyclingOrdersPage {
  private readonly api = inject(Api);
  private readonly dialog = inject(Dialogs);
  private readonly router = inject(Router);
  private readonly session = inject(Session);

  protected get canManage(): boolean {
    return this.session.can('production.manage');
  }
  protected readonly statuses = STATUSES;
  protected readonly tone = statusTone;
  protected readonly search = signal('');
  protected readonly status = signal('');
  protected readonly list = new ListStore<UpcyclingOrder>((query) => this.api.list<UpcyclingOrder>('upcycling/orders', { ...query, search: this.search(), status: this.status() }));
  protected readonly columns: Column<UpcyclingOrder>[] = [
    { key: 'number', header: 'upcycling.orders.number', width: '170px' },
    { key: 'article', header: 'upcycling.articles.one' },
    { key: 'waste', header: 'upcycling.orders.usedNeeded', align: 'end' },
    { key: 'pieces', header: 'production.of.producedPlanned', align: 'end', hideBelow: 700 },
    { key: 'dates', header: 'production.of.startedOn', hideBelow: 1100 },
    { key: 'status', header: 'fields.status' },
  ];

  /** How much of the waste it needs it used, capped at the full bar. */
  protected share(order: UpcyclingOrder): number {
    return Math.min(100, (Number(order.used_kg) / Number(order.needed_kg)) * 100);
  }

  protected open(order: UpcyclingOrder): void {
    void this.router.navigate(['/upcycling/orders', order.ulid]);
  }

  /** A new order opens on its own page, where its lots are picked. */
  protected create(): void {
    this.dialog.open<UpcyclingOrderDialog, UpcyclingOrder | null, UpcyclingOrder>(UpcyclingOrderDialog, { data: null }).afterClosed().subscribe((saved) => saved && this.open(saved));
  }
}

/** What upcycling did over the year: waste kept out of disposal, what it became, what it was worth and saved. */
@Component({
  imports: [TranslocoDirective, PageHeaderComponent, KpiComponent, StateComponent, NumberPipe, MoneyPipe, KgPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-page-header [title]="t('upcycling.impact.title')" [subtitle]="t('upcycling.impact.subtitle', { year })" />
      <dw-state [loading]="stats() === undefined" [error]="failed()" (retry)="reload()">
        @if (stats(); as s) {
          <div class="dw-grid-4 kpis">
            <dw-kpi [label]="t('upcycling.impact.upcycled')" [value]="s.totals.upcycled_kg | dwKg" [hint]="t('upcycling.impact.lots', { count: s.totals.lots_used })" tone="success" />
            <dw-kpi [label]="t('upcycling.impact.pieces')" [value]="s.totals.pieces_produced | dwNumber" [hint]="t('upcycling.impact.orders', { count: s.totals.orders })" />
            @if (s.totals.produced_value !== null) {
              <dw-kpi [label]="t('upcycling.impact.value')" [value]="s.totals.produced_value | dwMoney: s.currency" [hint]="t('upcycling.impact.valueHint')" />
            }
            @if (s.totals.material_value !== null) {
              <dw-kpi [label]="t('upcycling.impact.avoided')" [value]="s.totals.avoided_disposal_cost === null ? '—' : (s.totals.avoided_disposal_cost | dwMoney: s.currency)"
                [hint]="s.totals.avoided_disposal_cost === null ? t('upcycling.impact.avoidedUnknown') : t('upcycling.impact.avoidedHint', { kg: (s.totals.avoided_disposal_kg | dwKg) })" />
            }
          </div>

          <div class="cols">
            <section class="dw-panel">
              <div class="dw-panel-head"><h2 class="dw-h2">{{ t('upcycling.impact.byType') }}</h2></div>
              @if (s.by_waste_type.length === 0) { <p class="empty">{{ t('upcycling.impact.none') }}</p> } @else {
                <ul class="bars">
                  @for (row of s.by_waste_type; track row.waste_type) {
                    <li><span class="name"><b>{{ row.code }}</b> {{ row.name }}</span><span class="bar"><span [style.inline-size.%]="part(+row.kg, s)"></span></span><strong>{{ row.kg | dwKg }}</strong></li>
                  }
                </ul>
              }
            </section>
            <section class="dw-panel">
              <div class="dw-panel-head"><h2 class="dw-h2">{{ t('upcycling.impact.byArticle') }}</h2></div>
              @if (s.by_article.length === 0) { <p class="empty">{{ t('upcycling.impact.noPieces') }}</p> } @else {
                <table class="dw-table">
                  <tbody>@for (row of s.by_article; track row.article) { <tr><td><b>{{ row.reference }}</b>&nbsp;<span class="dw-faint">{{ row.name }}</span></td><td class="num">{{ row.pieces | dwNumber }}</td></tr> }</tbody>
                </table>
              }
            </section>
          </div>
          @if (s.by_month.length > 0) {
            <section class="dw-panel">
              <div class="dw-panel-head"><h2 class="dw-h2">{{ t('upcycling.impact.byMonth') }}</h2></div>
              <div class="months">
                @for (row of s.by_month; track row.month) {
                  <div class="month"><span class="col"><span [style.block-size.%]="monthPart(+row.kg, s)"></span></span><small>{{ row.month }}</small><b>{{ +row.kg | dwNumber: 0 }}</b></div>
                }
              </div>
            </section>
          }
          <p class="dw-muted note">{{ t('upcycling.impact.note') }}</p>
        }
      </dw-state>
    </ng-container>
  `,
  styles: `
    :host { display: grid; gap: var(--dw-4); }
    .kpis, .cols { margin-block-end: var(--dw-4); }
    .cols { display: grid; gap: var(--dw-4); grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); }
    .bars { list-style: none; margin: 0; padding: 8px 20px 16px; display: grid; gap: 10px; }
    .bars li { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr) auto; gap: 12px; align-items: center; font-variant-numeric: tabular-nums; }
    .name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; }
    .bar { block-size: 8px; border-radius: 4px; background: var(--dw-surface-3, var(--dw-line-soft)); overflow: hidden; }
    .bar span { display: block; block-size: 100%; background: var(--dw-success, var(--dw-primary)); }
    .num { text-align: end; font-variant-numeric: tabular-nums; }
    .months { display: flex; gap: 10px; align-items: flex-end; padding: 8px 20px 16px; overflow-x: auto; }
    .month { display: grid; justify-items: center; gap: 4px; min-inline-size: 44px; font-variant-numeric: tabular-nums; }
    .col { display: flex; align-items: flex-end; block-size: 110px; inline-size: 22px; border-radius: 4px; background: var(--dw-surface-3, var(--dw-line-soft)); overflow: hidden; }
    .col span { display: block; inline-size: 100%; background: var(--dw-success, var(--dw-primary)); }
    .empty { margin: 0; padding: 8px 20px 20px; color: var(--dw-ink-3); }
    .note { margin: var(--dw-3) 0 0; font-size: 12.5px; }
  `,
})
export class UpcyclingImpactPage {
  private readonly api = inject(Api);
  protected readonly year = new Date().getFullYear();
  protected readonly failed = signal<unknown>(null);
  protected readonly stats = signal<UpcyclingStats | undefined>(undefined);

  constructor() {
    this.reload();
  }

  protected reload(): void {
    this.failed.set(null);
    this.stats.set(undefined);
    this.api.get<UpcyclingStats>('upcycling/stats').subscribe({ next: (stats) => this.stats.set(stats), error: (error) => this.failed.set(error) });
  }

  protected part(kg: number, stats: UpcyclingStats): number {
    const most = Math.max(...stats.by_waste_type.map((row) => Number(row.kg)), 0);

    return most > 0 ? (kg / most) * 100 : 0;
  }

  protected monthPart(kg: number, stats: UpcyclingStats): number {
    const most = Math.max(...stats.by_month.map((row) => Number(row.kg)), 0);

    return most > 0 ? Math.max(2, (kg / most) * 100) : 0;
  }
}
