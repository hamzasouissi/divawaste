import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { TranslocoDirective } from '@jsverse/transloco';
import { firstValueFrom } from 'rxjs';
import { ButtonDirective } from 'primeng/button';
import { InputText } from 'primeng/inputtext';
import { Textarea } from 'primeng/textarea';
import { ToggleSwitch } from 'primeng/toggleswitch';

import { Api } from '../../core/api/api';
import { Session } from '../../core/auth/session';
import { Toast } from '../../core/feedback/toast';
import { DatePipe, KgPipe, MoneyPipe, NumberPipe } from '../../core/format/pipes';
import { Locale } from '../../core/i18n/i18n';
import { Confirm } from '../../ui/confirm';
import { Column, TABLE } from '../../ui/data-table';
import { DateComponent } from '../../ui/date';
import { DIALOG_PARTS, DialogRef, Dialogs, dialogData } from '../../ui/dialog';
import { FIELD } from '../../ui/field';
import { FilterBarComponent } from '../../ui/filter-bar';
import { IconComponent } from '../../ui/icon';
import { ListStore } from '../../ui/list-store';
import { PageHeaderComponent, StatusComponent } from '../../ui/page';
import { SELECT } from '../../ui/select';
import { StateComponent } from '../../ui/state';
import { DECIMAL, ProductionLists, blankToNull, decimal } from '../production/production-data';
import { Catalogue, CatalogueProduct, CatalogueRequest, CatalogueRequestStatus, catalogueLink } from './upcycling-data';

const REQUEST_STATUSES: CatalogueRequestStatus[] = ['new', 'answered', 'converted', 'declined'];
const REQUEST_TONES: Record<CatalogueRequestStatus, 'info' | 'neutral' | 'success' | 'danger'> = { new: 'info', answered: 'neutral', converted: 'success', declined: 'danger' };
const photoUrl = (ulid: string): string => `/api/v1/upcycling/catalogue/photos/${ulid}`;

/** What the page says above the products, how buyers reach the company, and whether the link answers. */
@Component({
  imports: [ReactiveFormsModule, TranslocoDirective, ButtonDirective, InputText, Textarea, ToggleSwitch, ...FIELD, ...DIALOG_PARTS],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-dialog-title>{{ t('upcycling.catalogue.settings') }}</dw-dialog-title>
      <form [formGroup]="form" (ngSubmit)="submit()" novalidate>
        <div class="dw-dialog-body">
          <div class="dw-form">
            <div class="dw-span-2 dw-switch"><p-toggleswitch formControlName="is_public" inputId="catalogue-public" /><label for="catalogue-public">{{ t('upcycling.catalogue.public') }}</label></div>
            <p class="dw-span-2 dw-muted hint">{{ t('upcycling.catalogue.publicHint') }}</p>
            <dw-field class="dw-span-2" [label]="t('upcycling.catalogue.pageTitle')"><input pInputText formControlName="title" maxlength="191" [placeholder]="t('upcycling.catalogue.pageTitlePlaceholder')" /></dw-field>
            <dw-field class="dw-span-2" [label]="t('upcycling.catalogue.intro')"><textarea pTextarea formControlName="intro" rows="4" maxlength="2000" [placeholder]="t('upcycling.catalogue.introPlaceholder')"></textarea></dw-field>
            <dw-field [label]="t('upcycling.catalogue.contactEmail')"><input pInputText type="email" formControlName="contact_email" maxlength="191" /></dw-field>
            <dw-field [label]="t('upcycling.catalogue.contactPhone')"><input pInputText formControlName="contact_phone" maxlength="30" /></dw-field>
          </div>
        </div>
        <div class="dw-dialog-foot">
          <button pButton type="button" severity="secondary" outlined dwDialogClose>{{ t('common.cancel') }}</button>
          <button pButton type="submit" [disabled]="busy()">{{ t('common.save') }}</button>
        </div>
      </form>
    </ng-container>
  `,
  styles: '.dw-dialog-body { inline-size: min(620px, 90vw); } .hint { margin: -6px 0 0; font-size: 12.5px; }',
})
export class CatalogueSettingsDialog {
  protected readonly data = dialogData<Catalogue>();
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly ref = inject(DialogRef);
  protected readonly busy = signal(false);
  protected readonly form = inject(FormBuilder).nonNullable.group({
    is_public: [this.data.is_public],
    title: [this.data.title ?? ''],
    intro: [this.data.intro ?? ''],
    contact_email: [this.data.contact_email ?? '', Validators.email],
    contact_phone: [this.data.contact_phone ?? ''],
  });

  protected async submit(): Promise<void> {
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }
    this.busy.set(true);
    try {
      this.ref.close(await firstValueFrom(this.api.put<Catalogue>('upcycling/catalogue', blankToNull(this.form.getRawValue()))));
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

/**
 * The sheet of a product: what buyers read of it, its price, its photos, and whether it is shown. Beside it, what
 * DivaWaste knows and writes for the company: stock, composition, recycled content.
 */
@Component({
  imports: [ReactiveFormsModule, TranslocoDirective, ButtonDirective, InputText, Textarea, ToggleSwitch, ...FIELD, ...DIALOG_PARTS, IconComponent, NumberPipe, KgPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-dialog-title>{{ product().article.reference }} — {{ product().article.name }}</dw-dialog-title>
      <form [formGroup]="form" (ngSubmit)="submit()" novalidate>
        <div class="dw-dialog-body">
          <ul class="facts">
            <li><span>{{ t('upcycling.catalogue.inStock') }}</span><strong>{{ product().in_stock | dwNumber }}</strong></li>
            <li><span>{{ t('upcycling.catalogue.recycled') }}</span><strong>{{ product().recycled_content_pct === null ? '—' : (product().recycled_content_pct | dwNumber: 1) + ' %' }}</strong></li>
            <li><span>{{ t('upcycling.catalogue.composition') }}</span><strong>{{ product().composition ?? '—' }}</strong></li>
            <li><span>{{ t('upcycling.catalogue.wastePerPiece') }}</span><strong>{{ product().waste_kg_per_piece | dwKg }}</strong></li>
          </ul>
          <p class="dw-muted hint">{{ t('upcycling.catalogue.factsHint') }}</p>

          <div class="dw-form">
            <div class="dw-span-2 dw-switch"><p-toggleswitch formControlName="is_published" inputId="sheet-published" /><label for="sheet-published">{{ t('upcycling.catalogue.published') }}</label></div>
            <dw-field class="dw-span-2" [label]="t('upcycling.catalogue.productTitle')"><input pInputText formControlName="title" maxlength="191" [placeholder]="product().article.name" /></dw-field>
            <dw-field class="dw-span-2" [label]="t('fields.description')"><textarea pTextarea formControlName="description" rows="4" maxlength="4000" [placeholder]="t('upcycling.catalogue.descriptionPlaceholder')"></textarea></dw-field>
            <dw-field [label]="t('upcycling.catalogue.price')">
              <input pInputText formControlName="price" inputmode="decimal" />
              <small dwHint>{{ t('upcycling.catalogue.priceHint') }}</small>
            </dw-field>
            <dw-field [label]="t('production.currency')"><input pInputText formControlName="currency_code" maxlength="3" [placeholder]="currency" class="dw-mono" /></dw-field>
            <dw-field [label]="t('upcycling.catalogue.minQuantity')"><input pInputText type="number" formControlName="min_quantity" min="1" /></dw-field>
            <dw-field [label]="t('upcycling.catalogue.leadTime')"><input pInputText type="number" formControlName="lead_time_days" min="0" max="365" /></dw-field>
          </div>

          <section class="photos">
            <h3 class="dw-h3">{{ t('upcycling.catalogue.photos') }}</h3>
            <div class="grid">
              @for (photo of product().photos; track photo.ulid) {
                <figure><img [src]="url(photo.ulid)" [alt]="product().title" loading="lazy" />
                  <button pButton text rounded severity="secondary" class="dw-icon-btn remove" type="button" (click)="remove(photo.ulid)" [disabled]="busy()" [attr.aria-label]="t('common.remove')" [title]="t('common.remove')"><dw-icon>close</dw-icon></button>
                </figure>
              }
              @if (product().photos.length < 6) {
                <label class="add" [class.busy]="busy()"><dw-icon>add_photo_alternate</dw-icon><span>{{ t('upcycling.catalogue.addPhoto') }}</span>
                  <input #file type="file" accept="image/jpeg,image/png,image/webp" (change)="upload(file)" [disabled]="busy()" hidden />
                </label>
              }
            </div>
            <small class="dw-faint">{{ t('upcycling.catalogue.photosHint') }}</small>
          </section>
        </div>
        <div class="dw-dialog-foot">
          <button pButton type="button" severity="secondary" outlined (click)="ref.close(product())">{{ t('common.close') }}</button>
          <button pButton type="submit" [disabled]="busy()">{{ t('common.save') }}</button>
        </div>
      </form>
    </ng-container>
  `,
  styles: `
    .dw-dialog-body { inline-size: min(720px, 92vw); display: grid; gap: var(--dw-4); }
    .facts { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 1px; background: var(--dw-line-soft); border: 1px solid var(--dw-line-soft); border-radius: var(--dw-radius); overflow: hidden; }
    .facts li { display: grid; gap: 2px; padding: 10px 12px; background: var(--dw-surface); }
    .facts span { font-size: 12px; color: var(--dw-ink-3); } .facts strong { font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
    .hint { margin: -8px 0 0; font-size: 12.5px; }
    .photos { display: grid; gap: var(--dw-2); }
    .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: 10px; }
    figure { position: relative; margin: 0; aspect-ratio: 1; border-radius: var(--dw-radius); overflow: hidden; background: var(--dw-surface-2, var(--dw-line-soft)); }
    figure img { inline-size: 100%; block-size: 100%; object-fit: cover; display: block; }
    .remove { position: absolute; inset-block-start: 4px; inset-inline-end: 4px; background: color-mix(in srgb, var(--dw-surface) 85%, transparent) !important; }
    .add { display: grid; place-content: center; justify-items: center; gap: 4px; aspect-ratio: 1; border: 1.5px dashed var(--dw-line); border-radius: var(--dw-radius); cursor: pointer; color: var(--dw-ink-2); font-size: 12.5px; text-align: center; padding: 6px; }
    .add:hover { border-color: var(--dw-primary); color: var(--dw-primary); } .add.busy { opacity: .6; cursor: progress; }
  `,
})
export class ProductSheetDialog {
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  protected readonly ref = inject(DialogRef);
  protected readonly currency = inject(Session).company()?.currency_code ?? '';
  protected readonly product = signal(dialogData<CatalogueProduct>());
  protected readonly busy = signal(false);
  private readonly sheet = this.product().sheet;
  protected readonly form = inject(FormBuilder).nonNullable.group({
    is_published: [this.sheet?.is_published ?? false],
    title: [this.sheet?.title ?? ''],
    description: [this.sheet?.description ?? ''],
    price: [this.sheet?.price === null || this.sheet?.price === undefined ? '' : String(+this.sheet.price), DECIMAL],
    currency_code: [this.sheet?.currency ?? ''],
    min_quantity: [this.sheet?.min_quantity ?? (null as number | null), Validators.min(1)],
    lead_time_days: [this.sheet?.lead_time_days ?? (null as number | null), [Validators.min(0), Validators.max(365)]],
  });

  protected url = photoUrl;

  protected async upload(input: HTMLInputElement): Promise<void> {
    const file = input.files?.[0];
    input.value = '';
    if (!file) {
      return;
    }
    const body = new FormData();
    body.append('file', file);
    await this.run(this.api.post<CatalogueProduct>(`upcycling/catalogue/products/${this.product().article.ulid}/photos`, body));
  }

  protected async remove(photo: string): Promise<void> {
    await this.run(this.api.delete<CatalogueProduct>(`upcycling/catalogue/products/${this.product().article.ulid}/photos/${photo}`));
  }

  protected async submit(): Promise<void> {
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }
    const value = this.form.getRawValue();
    const price = decimal(value.price);
    const body = blankToNull({ ...value, price, currency_code: price === null ? value.currency_code : value.currency_code || this.currency });
    this.busy.set(true);
    try {
      this.ref.close(await firstValueFrom(this.api.put<CatalogueProduct>(`upcycling/catalogue/products/${this.product().article.ulid}`, body)));
      this.toast.success('common.saved');
    } catch (error) {
      if (!this.toast.applyValidation(this.form, error)) {
        this.toast.error(error);
      }
    } finally {
      this.busy.set(false);
    }
  }

  private async run(call: ReturnType<Api['post']>): Promise<void> {
    this.busy.set(true);
    try {
      this.product.set((await firstValueFrom(call)) as unknown as CatalogueProduct);
    } catch (error) {
      this.toast.error(error);
    } finally {
      this.busy.set(false);
    }
  }
}

/** The catalogue: its public link, and a card per upcycled article with what buyers see of it. */
@Component({
  imports: [TranslocoDirective, PageHeaderComponent, StateComponent, StatusComponent, ButtonDirective, InputText, IconComponent, NumberPipe, MoneyPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-page-header [title]="t('upcycling.catalogue.title')" [subtitle]="t('upcycling.catalogue.subtitle')">
        @if (catalogue()?.is_public) { <a pButton severity="secondary" outlined [href]="link()" target="_blank" rel="noopener"><dw-icon>open_in_new</dw-icon>{{ t('upcycling.catalogue.open') }}</a> }
        @if (canManage) { <button pButton type="button" (click)="settings()"><dw-icon>tune</dw-icon>{{ t('upcycling.catalogue.settings') }}</button> }
      </dw-page-header>
      <dw-state [loading]="catalogue() === undefined" [error]="failed()" (retry)="reload()">
        @if (catalogue(); as c) {
          <section class="dw-panel link" [class.on]="c.is_public">
            <dw-icon class="state">{{ c.is_public ? 'public' : 'lock' }}</dw-icon>
            <div class="what">
              <strong>{{ t(c.is_public ? 'upcycling.catalogue.isPublic' : 'upcycling.catalogue.isPrivate') }}</strong>
              <span class="dw-muted">{{ t(c.is_public ? 'upcycling.catalogue.isPublicHint' : 'upcycling.catalogue.isPrivateHint', { count: published() }) }}</span>
            </div>
            <div class="url">
              <input pInputText readonly [value]="link()" class="dw-mono" [attr.aria-label]="t('upcycling.catalogue.link')" (focus)="$any($event.target).select()" />
              <button pButton type="button" severity="secondary" outlined (click)="copy()"><dw-icon>content_copy</dw-icon>{{ t('upcycling.catalogue.copy') }}</button>
              @if (canManage) { <button pButton text type="button" severity="secondary" (click)="renew()" [title]="t('upcycling.catalogue.renewHint')"><dw-icon>autorenew</dw-icon>{{ t('upcycling.catalogue.renew') }}</button> }
            </div>
            @if (c.new_requests > 0) {
              <button pButton text type="button" class="requests" (click)="requests()"><dw-icon>mark_email_unread</dw-icon>{{ t('upcycling.catalogue.newRequests', { count: c.new_requests }) }}</button>
            }
          </section>

          @if ((c.products ?? []).length === 0) {
            <div class="dw-panel empty"><dw-icon>storefront</dw-icon><p><strong>{{ t('upcycling.catalogue.empty') }}</strong></p><p class="dw-muted">{{ t('upcycling.catalogue.emptyHint') }}</p></div>
          } @else {
            <div class="cards">
              @for (p of c.products; track p.article.ulid) {
                <button type="button" class="card" (click)="edit(p)" [disabled]="!canManage">
                  <span class="photo">@if (p.photos[0]; as photo) { <img [src]="url(photo.ulid)" [alt]="p.title" loading="lazy" /> } @else { <dw-icon>image</dw-icon> }</span>
                  <span class="body">
                    <span class="top"><span class="dw-mono ref">{{ p.article.reference }}</span>
                      <dw-status kind="catalogue" [value]="p.sheet?.is_published ? 'published' : 'draft'" [tone]="p.sheet?.is_published ? 'success' : 'neutral'"
                        [label]="t(p.sheet?.is_published ? 'upcycling.catalogue.publishedTag' : 'upcycling.catalogue.draftTag')" /></span>
                    <strong class="name">{{ p.title }}</strong>
                    <span class="price">{{ p.sheet?.price ? (p.sheet!.price | dwMoney: (p.sheet!.currency ?? currency)) : t('upcycling.catalogue.onRequest') }}</span>
                    <span class="meta">
                      <span><dw-icon>inventory_2</dw-icon>{{ t('upcycling.catalogue.stock', { count: p.in_stock }) }}</span>
                      @if (p.recycled_content_pct !== null) { <span><dw-icon>recycling</dw-icon>{{ p.recycled_content_pct | dwNumber: 0 }} %</span> }
                    </span>
                  </span>
                </button>
              }
            </div>
          }
        }
      </dw-state>
    </ng-container>
  `,
  styles: `
    :host { display: grid; gap: var(--dw-4); }
    .link { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 6px 14px; align-items: center; padding: 16px 20px; }
    .link .state { font-size: 28px; color: var(--dw-ink-3); grid-row: span 2; } .link.on .state { color: var(--dw-success); }
    .what { display: grid; gap: 2px; } .what span { font-size: 13px; }
    .url { grid-column: 2; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .url input { flex: 1 1 280px; min-inline-size: 0; font-size: 12.5px; }
    .requests { grid-column: 2; justify-self: start; }
    .empty { display: grid; justify-items: center; text-align: center; padding: 40px 20px; gap: 4px; } .empty > dw-icon { font-size: 40px; color: var(--dw-ink-3); } .empty p { margin: 0; }
    .cards { display: grid; gap: var(--dw-3); grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); }
    .card { all: unset; box-sizing: border-box; display: grid; grid-template-rows: auto auto; align-content: start; border: 1px solid var(--dw-line-soft); border-radius: var(--dw-radius-lg, 12px); overflow: hidden; background: var(--dw-surface); cursor: pointer; transition: border-color .15s, box-shadow .15s; }
    .card:hover:not(:disabled) { border-color: var(--dw-primary); box-shadow: 0 2px 10px rgb(0 0 0 / .06); } .card:focus-visible { outline: 2px solid var(--dw-primary); outline-offset: 2px; } .card:disabled { cursor: default; }
    .photo { position: relative; display: grid; place-items: center; aspect-ratio: 4 / 3; overflow: hidden; background: var(--dw-surface-2, var(--dw-line-soft)); color: var(--dw-ink-3); } .photo dw-icon { font-size: 36px; }
    .photo img { position: absolute; inset: 0; inline-size: 100%; block-size: 100%; object-fit: cover; display: block; }
    .body { display: grid; gap: 6px; padding: 12px 14px 14px; align-content: start; }
    .top { display: flex; justify-content: space-between; align-items: center; gap: 8px; } .ref { font-size: 12px; color: var(--dw-ink-3); }
    .name { font-size: 15px; line-height: 20px; } .price { font-weight: 600; font-variant-numeric: tabular-nums; }
    .meta { display: flex; flex-wrap: wrap; gap: 12px; font-size: 12.5px; color: var(--dw-ink-2); } .meta span { display: inline-flex; align-items: center; gap: 4px; } .meta dw-icon { font-size: 16px; }
  `,
})
export class CataloguePage {
  private readonly api = inject(Api);
  private readonly dialog = inject(Dialogs);
  private readonly toast = inject(Toast);
  private readonly confirm = inject(Confirm);
  private readonly router = inject(Router);
  private readonly session = inject(Session);

  protected get canManage(): boolean {
    return this.session.can('production.manage');
  }
  protected readonly currency = this.session.company()?.currency_code ?? '';
  protected readonly catalogue = signal<Catalogue | undefined>(undefined);
  protected readonly failed = signal<unknown>(null);
  protected readonly link = computed(() => catalogueLink(this.catalogue()?.token ?? ''));
  protected readonly published = computed(() => (this.catalogue()?.products ?? []).filter((product) => product.sheet?.is_published).length);
  protected url = photoUrl;

  constructor() {
    this.reload();
  }

  protected reload(): void {
    this.failed.set(null);
    this.catalogue.set(undefined);
    this.api.get<Catalogue>('upcycling/catalogue').subscribe({ next: (catalogue) => this.catalogue.set(catalogue), error: (error) => this.failed.set(error) });
  }

  protected settings(): void {
    const current = this.catalogue();
    if (current) {
      this.dialog.open<CatalogueSettingsDialog, Catalogue, Catalogue>(CatalogueSettingsDialog, { data: current }).afterClosed()
        .subscribe((saved) => saved && this.catalogue.set({ ...current, ...saved, products: current.products }));
    }
  }

  protected edit(product: CatalogueProduct): void {
    this.dialog.open<ProductSheetDialog, CatalogueProduct, CatalogueProduct>(ProductSheetDialog, { data: product }).afterClosed().subscribe((saved) => {
      const current = this.catalogue();
      if (saved && current) {
        this.catalogue.set({ ...current, products: (current.products ?? []).map((item) => (item.article.ulid === saved.article.ulid ? saved : item)) });
      }
    });
  }

  protected async copy(): Promise<void> {
    try {
      await navigator.clipboard.writeText(this.link());
      this.toast.success('upcycling.catalogue.copied');
    } catch {
      this.toast.info('upcycling.catalogue.copyByHand');
    }
  }

  /** A new link: whoever has the old one can no longer open the catalogue. */
  protected async renew(): Promise<void> {
    if (!(await this.confirm.ask({ title: this.toast.text('upcycling.catalogue.renewTitle'), message: this.toast.text('upcycling.catalogue.renewHint'), danger: true }))) {
      return;
    }
    try {
      const renewed = await firstValueFrom(this.api.post<Catalogue>('upcycling/catalogue/link'));
      this.catalogue.update((current) => current && { ...current, token: renewed.token });
      this.toast.success('upcycling.catalogue.renewed');
    } catch (error) {
      this.toast.error(error);
    }
  }

  protected requests(): void {
    void this.router.navigate(['/upcycling/requests']);
  }
}

/** A buyer's request becomes a client order: for a client already known, or one made from the buyer. */
@Component({
  imports: [ReactiveFormsModule, TranslocoDirective, ButtonDirective, InputText, ...FIELD, ...SELECT, ...DIALOG_PARTS, DateComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-dialog-title>{{ t('upcycling.requests.toOrder') }}</dw-dialog-title>
      <form [formGroup]="form" (ngSubmit)="submit()" novalidate>
        <div class="dw-dialog-body">
          <div class="dw-form">
            <dw-field class="dw-span-2" [label]="t('production.clients.one')">
              <dw-select formControlName="client">
                <dw-option value="" [label]="t('upcycling.requests.newClient')" />
                @for (client of clients(); track client.ulid) { <dw-option [value]="client.ulid" [label]="client.code + ' — ' + client.name" /> }
              </dw-select>
            </dw-field>
            @if (!form.controls.client.value) {
              <dw-field [label]="t('upcycling.requests.clientCode')"><input pInputText formControlName="code" maxlength="40" class="dw-mono" /></dw-field>
              <dw-field [label]="t('upcycling.requests.clientName')"><input pInputText formControlName="name" maxlength="191" /></dw-field>
            }
            @if (!data.article) {
              <dw-field class="dw-span-2" [label]="t('upcycling.articles.one')">
                <dw-select formControlName="article">@for (article of articles(); track article.ulid) { <dw-option [value]="article.ulid" [label]="article.reference + ' — ' + article.name" /> }</dw-select>
              </dw-field>
            }
            <dw-field [label]="t('production.orders.number')"><input pInputText formControlName="order_number" maxlength="60" required /></dw-field>
            <dw-field [label]="t('fields.quantity')"><input pInputText type="number" formControlName="quantity" min="1" required /></dw-field>
            @if (money) {
              <dw-field [label]="t('upcycling.catalogue.price')"><input pInputText formControlName="unit_price" inputmode="decimal" /></dw-field>
              <dw-field [label]="t('production.currency')"><input pInputText formControlName="currency_code" maxlength="3" [placeholder]="currency" class="dw-mono" /></dw-field>
            }
            <dw-field [label]="t('production.orders.dueOn')"><dw-date formControlName="due_on" /></dw-field>
          </div>
        </div>
        <div class="dw-dialog-foot">
          <button pButton type="button" severity="secondary" outlined dwDialogClose>{{ t('common.cancel') }}</button>
          <button pButton type="submit" [disabled]="busy()">{{ t('upcycling.requests.toOrder') }}</button>
        </div>
      </form>
    </ng-container>
  `,
  styles: '.dw-dialog-body { inline-size: min(620px, 90vw); }',
})
export class RequestOrderDialog {
  protected readonly data = dialogData<CatalogueRequest>();
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly ref = inject(DialogRef);
  private readonly session = inject(Session);
  protected readonly money = this.session.can('production.finance.view');
  protected readonly currency = this.session.company()?.currency_code ?? '';
  protected readonly clients = toSignal(inject(ProductionLists).clients(), { initialValue: [] });
  protected readonly articles = toSignal(this.api.all<{ ulid: string; reference: string; name: string }>('upcycling/articles'), { initialValue: [] });
  protected readonly busy = signal(false);
  private readonly buyer = this.data.buyer_company || this.data.buyer_name;
  protected readonly form = inject(FormBuilder).nonNullable.group({
    client: [''],
    code: [this.buyer.normalize('NFD').replace(/[^A-Za-z0-9]/g, '').slice(0, 12).toUpperCase()],
    name: [this.buyer],
    article: [this.data.article?.ulid ?? ''],
    order_number: [`CAT-${new Date().toISOString().slice(0, 10).replace(/-/g, '')}-${this.data.ulid.slice(-4)}`, Validators.required],
    quantity: [this.data.quantity ?? (null as number | null), [Validators.required, Validators.min(1)]],
    unit_price: [this.data.price === null ? '' : String(+this.data.price), DECIMAL],
    currency_code: [this.data.currency ?? ''],
    due_on: [''],
  });

  protected async submit(): Promise<void> {
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }
    const value = this.form.getRawValue();
    const body = blankToNull({
      client: value.client,
      new_client: value.client ? null : { code: value.code.trim(), name: value.name.trim() },
      article: this.data.article ? null : value.article,
      order_number: value.order_number,
      quantity: value.quantity,
      unit_price: this.money ? decimal(value.unit_price) : null,
      currency_code: this.money ? value.currency_code || (value.unit_price ? this.currency : '') : '',
      due_on: value.due_on,
    });
    this.busy.set(true);
    try {
      this.ref.close(await firstValueFrom(this.api.post<CatalogueRequest>(`upcycling/catalogue/requests/${this.data.ulid}/order`, body)));
      this.toast.success('upcycling.requests.ordered');
    } catch (error) {
      if (!this.toast.applyValidation(this.form, error)) {
        this.toast.error(error);
      }
    } finally {
      this.busy.set(false);
    }
  }
}

/** A request read in full: the buyer, what they asked, and what the company does with it. */
@Component({
  imports: [ReactiveFormsModule, TranslocoDirective, ButtonDirective, Textarea, ...FIELD, ...DIALOG_PARTS, IconComponent, StatusComponent, DatePipe, NumberPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-dialog-title>{{ t('upcycling.requests.one') }} — {{ request().buyer_name }}</dw-dialog-title>
      <div class="dw-dialog-body">
        <div class="head">
          <dw-status kind="catalogueRequest" [value]="request().status" [tone]="tones[request().status]" [label]="t('upcycling.requests.status.' + request().status)" />
          <span class="dw-faint">{{ request().created_at | dwDate: 'long' }}</span>
        </div>
        <dl class="facts">
          <dt>{{ t('upcycling.requests.buyer') }}</dt><dd>{{ request().buyer_name }}@if (request().buyer_company) { — {{ request().buyer_company }} }</dd>
          <dt>{{ t('fields.email') }}</dt><dd><a [href]="'mailto:' + request().email">{{ request().email }}</a></dd>
          @if (request().phone) { <dt>{{ t('fields.phone') }}</dt><dd><a [href]="'tel:' + request().phone">{{ request().phone }}</a></dd> }
          <dt>{{ t('upcycling.articles.one') }}</dt><dd>{{ request().article ? request().article!.reference + ' — ' + request().article!.name : t('upcycling.requests.general') }}</dd>
          @if (request().quantity) { <dt>{{ t('fields.quantity') }}</dt><dd>{{ request().quantity | dwNumber }}</dd> }
          @if (request().customer_order; as order) { <dt>{{ t('production.orders.one') }}</dt><dd><a class="dw-mono" [href]="'/production/orders/' + order.ulid" (click)="go($event, order.ulid)">{{ order.order_number }}</a></dd> }
          @if (request().handled_by) { <dt>{{ t('upcycling.requests.handledBy') }}</dt><dd>{{ request().handled_by }} · {{ request().handled_at | dwDate }}</dd> }
        </dl>
        @if (request().message) { <blockquote class="message">{{ request().message }}</blockquote> }
        @if (canManage && request().status !== 'converted') {
          <form [formGroup]="form" novalidate><dw-field [label]="t('upcycling.requests.notes')"><textarea pTextarea formControlName="notes" rows="2" maxlength="1000"></textarea></dw-field></form>
        } @else if (request().notes) { <p class="dw-muted">{{ request().notes }}</p> }
      </div>
      <div class="dw-dialog-foot">
        <a pButton severity="secondary" outlined [href]="mailto()"><dw-icon>reply</dw-icon>{{ t('upcycling.requests.reply') }}</a>
        @if (canManage && request().status !== 'converted') {
          @if (request().status !== 'declined') { <button pButton type="button" severity="danger" text (click)="set('declined')" [disabled]="busy()">{{ t('upcycling.requests.decline') }}</button> }
          @if (request().status !== 'answered') { <button pButton type="button" severity="secondary" outlined (click)="set('answered')" [disabled]="busy()">{{ t('upcycling.requests.markAnswered') }}</button> }
          <button pButton type="button" (click)="order()" [disabled]="busy()"><dw-icon>receipt_long</dw-icon>{{ t('upcycling.requests.toOrder') }}</button>
        }
      </div>
    </ng-container>
  `,
  styles: `
    .dw-dialog-body { inline-size: min(620px, 90vw); display: grid; gap: var(--dw-3); }
    .head { display: flex; gap: 10px; align-items: center; }
    .facts { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 6px 16px; margin: 0; font-size: 13.5px; }
    .facts dt { color: var(--dw-ink-3); } .facts dd { margin: 0; overflow-wrap: anywhere; }
    .message { margin: 0; padding: 10px 14px; border-inline-start: 3px solid var(--dw-primary); background: var(--dw-surface-2, var(--dw-line-soft)); border-radius: 0 var(--dw-radius) var(--dw-radius) 0; white-space: pre-wrap; }
    .dw-dialog-foot { flex-wrap: wrap; }
  `,
})
export class RequestDialog {
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly ref = inject(DialogRef);
  private readonly dialog = inject(Dialogs);
  private readonly router = inject(Router);
  private readonly transloco = inject(Locale);
  protected readonly canManage = inject(Session).can('production.manage');
  protected readonly request = signal(dialogData<CatalogueRequest>());
  protected readonly tones = REQUEST_TONES;
  protected readonly busy = signal(false);
  protected readonly form = inject(FormBuilder).nonNullable.group({ notes: [this.request().notes ?? ''] });

  protected mailto(): string {
    const subject = this.toast.text('upcycling.requests.replySubject', { product: this.request().article?.name ?? '' });

    return `mailto:${this.request().email}?subject=${encodeURIComponent(subject)}&lang=${this.transloco.lang()}`;
  }

  protected async set(status: CatalogueRequestStatus): Promise<void> {
    this.busy.set(true);
    try {
      this.ref.close(await firstValueFrom(this.api.put<CatalogueRequest>(`upcycling/catalogue/requests/${this.request().ulid}`, { status, notes: this.form.getRawValue().notes || null })));
      this.toast.success('common.saved');
    } catch (error) {
      this.toast.error(error);
    } finally {
      this.busy.set(false);
    }
  }

  protected order(): void {
    this.dialog.open<RequestOrderDialog, CatalogueRequest, CatalogueRequest>(RequestOrderDialog, { data: this.request() }).afterClosed().subscribe((done) => {
      if (done) {
        this.ref.close(done);
        if (done.customer_order) {
          void this.router.navigate(['/production/orders', done.customer_order.ulid]);
        }
      }
    });
  }

  protected go(event: Event, ulid: string): void {
    event.preventDefault();
    this.ref.close();
    void this.router.navigate(['/production/orders', ulid]);
  }
}

/** What buyers asked from the public catalogue, the new ones first. */
@Component({
  imports: [TranslocoDirective, PageHeaderComponent, ...TABLE, StatusComponent, FilterBarComponent, DatePipe, NumberPipe, ...SELECT],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-page-header [title]="t('upcycling.requests.title')" [subtitle]="t('upcycling.requests.subtitle')" />
      <div class="dw-panel">
        <dw-filter-bar [active]="status() ? 1 : 0" (cleared)="status.set(''); list.reload()">
          <dw-select [placeholder]="t('fields.status')" [value]="status()" (valueChange)="status.set($event); list.reload()">
            <dw-option value="" [label]="t('common.all')" />
            @for (item of statuses; track item) { <dw-option [value]="item" [label]="t('upcycling.requests.status.' + item)" /> }
          </dw-select>
        </dw-filter-bar>
        <dw-data-table [columns]="columns" [rows]="list.rows()" [loading]="list.loading()" [error]="list.error()" [total]="list.total()" [pageIndex]="list.page() - 1" [pageSize]="list.perPage()"
          [clickable]="true" [emptyTitle]="t('upcycling.requests.empty')" [emptyHint]="t('upcycling.requests.emptyHint')" emptyIcon="mail"
          (page)="list.setPage($event.pageIndex + 1, $event.pageSize)" (rowClick)="open($event)" (retry)="list.reload()">
          <ng-template dwCell="date" let-r>{{ r.created_at | dwDate }}</ng-template>
          <ng-template dwCell="buyer" let-r><strong [class.new]="r.status === 'new'">{{ r.buyer_name }}</strong>@if (r.buyer_company) { <div class="dw-faint sub">{{ r.buyer_company }}</div> }</ng-template>
          <ng-template dwCell="product" let-r>{{ r.article ? r.article.reference : t('upcycling.requests.general') }}@if (r.article) { <div class="dw-faint sub">{{ r.article.name }}</div> }</ng-template>
          <ng-template dwCell="quantity" let-r>{{ r.quantity === null ? '—' : (r.quantity | dwNumber) }}</ng-template>
          <ng-template dwCell="status" let-r><dw-status kind="catalogueRequest" [value]="r.status" [tone]="tone(r)" [label]="t('upcycling.requests.status.' + r.status)" />
            @if (r.customer_order) { <div class="dw-faint sub dw-mono">{{ r.customer_order.order_number }}</div> }</ng-template>
        </dw-data-table>
      </div>
    </ng-container>
  `,
  styles: '.sub { margin-block-start: 2px; font-size: 12.5px; } .new { color: var(--dw-primary); }',
})
export class CatalogueRequestsPage {
  private readonly api = inject(Api);
  private readonly dialog = inject(Dialogs);
  protected readonly statuses = REQUEST_STATUSES;
  protected readonly status = signal('');
  protected readonly list = new ListStore<CatalogueRequest>((query) => this.api.list<CatalogueRequest>('upcycling/catalogue/requests', { ...query, status: this.status() }));
  protected readonly columns: Column<CatalogueRequest>[] = [
    { key: 'date', header: 'fields.date', width: '130px' },
    { key: 'buyer', header: 'upcycling.requests.buyer' },
    { key: 'product', header: 'upcycling.articles.one', hideBelow: 700 },
    { key: 'quantity', header: 'fields.quantity', align: 'end', width: '110px', hideBelow: 900 },
    { key: 'status', header: 'fields.status', width: '160px' },
  ];

  constructor() {
    // Opened from a notification: that request at once.
    const wanted = inject(ActivatedRoute).snapshot.queryParamMap.get('request');
    if (wanted) {
      this.api.list<CatalogueRequest>('upcycling/catalogue/requests', { per_page: 200 }).subscribe((page) => {
        const found = page.data.find((item) => item.ulid === wanted);
        if (found) {
          this.open(found);
        }
      });
    }
  }

  protected tone(request: CatalogueRequest): 'info' | 'neutral' | 'success' | 'danger' {
    return REQUEST_TONES[request.status];
  }

  protected open(request: CatalogueRequest): void {
    this.dialog.open<RequestDialog, CatalogueRequest, CatalogueRequest>(RequestDialog, { data: request }).afterClosed().subscribe((changed) => changed && this.list.reload());
  }
}
