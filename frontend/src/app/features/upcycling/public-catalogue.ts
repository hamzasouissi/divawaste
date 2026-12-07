import { ChangeDetectionStrategy, Component, computed, effect, inject, input, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { Title } from '@angular/platform-browser';
import { TranslocoDirective, TranslocoService } from '@jsverse/transloco';
import { firstValueFrom } from 'rxjs';
import { ButtonDirective } from 'primeng/button';
import { InputText } from 'primeng/inputtext';
import { Textarea } from 'primeng/textarea';

import { Api } from '../../core/api/api';
import { Toast } from '../../core/feedback/toast';
import { KgPipe, MoneyPipe, NumberPipe } from '../../core/format/pipes';
import { Locale } from '../../core/i18n/i18n';
import { FIELD } from '../../ui/field';
import { IconComponent } from '../../ui/icon';
import { LanguageComponent } from '../../ui/language';
import { StateComponent } from '../../ui/state';
import { PublicCatalogue, PublicProduct } from './upcycling-data';

/**
 * The catalogue of upcycled products as buyers see it, without an account: who makes them, each product with its
 * photos, price, stock, what it is made of and the waste it saved, and a form to ask for a quote. Opened by the secret
 * link the company gives (/catalogue/:token).
 */
@Component({
  imports: [ReactiveFormsModule, TranslocoDirective, ButtonDirective, InputText, Textarea, ...FIELD, IconComponent, LanguageComponent, StateComponent, NumberPipe, MoneyPipe, KgPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <header class="bar">
        <div class="who">
          @if (page()?.company?.has_logo) { <img class="logo" [src]="base() + '/logo'" alt="" /> }
          <span>{{ page()?.company?.name }}</span>
        </div>
        <dw-language />
      </header>
      <main>
        <dw-state [loading]="page() === undefined && !missing()" [error]="failed()" (retry)="load()">
          @if (missing()) {
            <div class="gone"><dw-icon>link_off</dw-icon><h1 class="dw-h1">{{ t('upcycling.public.goneTitle') }}</h1><p class="dw-muted">{{ t('upcycling.public.goneBody') }}</p></div>
          } @else if (page(); as p) {
            <section class="hero">
              <p class="kicker"><dw-icon>recycling</dw-icon>{{ t('upcycling.public.kicker') }}</p>
              <h1>{{ p.title || t('upcycling.public.defaultTitle', { company: p.company.name }) }}</h1>
              @if (p.intro) { <p class="intro">{{ p.intro }}</p> }
              <div class="hero-foot">
                @if (totalKg() > 0) { <span class="saved"><dw-icon>eco</dw-icon>{{ t('upcycling.public.savedTotal', { kg: (totalKg() | dwKg) }) }}</span> }
                <button pButton type="button" (click)="ask(null)"><dw-icon>mail</dw-icon>{{ t('upcycling.public.contact') }}</button>
              </div>
            </section>

            @if (selected() !== undefined) {
              <section class="dw-panel detail" id="detail">
                @if (selected(); as product) {
                  <div class="gallery">
                    <div class="main">@if (product.photos[photo()]; as shown) { <img [src]="photoUrl(shown.ulid)" [alt]="product.title" /> } @else { <dw-icon>image</dw-icon> }</div>
                    @if (product.photos.length > 1) {
                      <div class="thumbs">@for (item of product.photos; track item.ulid; let i = $index) {
                        <button type="button" [class.on]="i === photo()" (click)="photo.set(i)" [attr.aria-label]="t('upcycling.public.photo', { n: i + 1 })"><img [src]="photoUrl(item.ulid)" alt="" loading="lazy" /></button>
                      }</div>
                    }
                  </div>
                  <div class="info">
                    <h2>{{ product.title }}</h2>
                    <p class="price">{{ product.price ? (product.price | dwMoney: (product.currency ?? '')) : t('upcycling.public.onRequest') }}@if (product.price) { <small>{{ t('upcycling.public.perPiece') }}</small> }</p>
                    @if (product.description) { <p class="text">{{ product.description }}</p> }
                    <ul class="facts">
                      <li><dw-icon>inventory_2</dw-icon>{{ product.in_stock > 0 ? t('upcycling.public.inStock', { count: product.in_stock }) : t('upcycling.public.madeToOrder') }}</li>
                      @if (product.min_quantity) { <li><dw-icon>shopping_cart</dw-icon>{{ t('upcycling.public.minQuantity', { count: product.min_quantity }) }}</li> }
                      @if (product.lead_time_days !== null) { <li><dw-icon>schedule</dw-icon>{{ t('upcycling.public.leadTime', { count: product.lead_time_days }) }}</li> }
                      @if (product.recycled_content_pct !== null) { <li><dw-icon>recycling</dw-icon>{{ t('upcycling.public.recycled', { pct: (product.recycled_content_pct | dwNumber: 0) }) }}</li> }
                      @if (product.composition) { <li><dw-icon>texture</dw-icon>{{ t('upcycling.public.composition', { value: product.composition }) }}</li> }
                      @if (product.waste_types.length > 0) { <li><dw-icon>content_cut</dw-icon>{{ t('upcycling.public.madeFrom', { types: product.waste_types.join(', ') }) }}</li> }
                      <li><dw-icon>eco</dw-icon>{{ t('upcycling.public.perPieceWaste', { kg: (product.waste_kg_per_piece | dwKg) }) }}@if (+product.upcycled_kg > 0) { · {{ t('upcycling.public.savedSoFar', { kg: (product.upcycled_kg | dwKg) }) }} }</li>
                    </ul>
                    <div class="actions">
                      <button pButton type="button" (click)="ask(product)"><dw-icon>request_quote</dw-icon>{{ t('upcycling.public.quote') }}</button>
                      <button pButton type="button" text severity="secondary" (click)="close()">{{ t('upcycling.public.back') }}</button>
                    </div>
                  </div>
                }
                @if (asking()) {
                  <form class="ask" [formGroup]="form" (ngSubmit)="send()" novalidate>
                    <h3 class="dw-h3">{{ selected() ? t('upcycling.public.quoteFor', { product: selected()!.title }) : t('upcycling.public.contact') }}</h3>
                    @if (sent()) {
                      <p class="sent"><dw-icon>check_circle</dw-icon>{{ t('upcycling.public.sent', { company: p.company.name }) }}</p>
                    } @else {
                      <div class="dw-form">
                        <dw-field [label]="t('upcycling.public.name')"><input pInputText formControlName="name" maxlength="191" required autocomplete="name" /></dw-field>
                        <dw-field [label]="t('upcycling.public.company')"><input pInputText formControlName="company" maxlength="191" autocomplete="organization" /></dw-field>
                        <dw-field [label]="t('fields.email')"><input pInputText type="email" formControlName="email" maxlength="191" required autocomplete="email" /></dw-field>
                        <dw-field [label]="t('fields.phone')"><input pInputText type="tel" formControlName="phone" maxlength="30" autocomplete="tel" /></dw-field>
                        @if (selected()) { <dw-field [label]="t('fields.quantity')"><input pInputText type="number" formControlName="quantity" min="1" /></dw-field> }
                        <dw-field class="dw-span-2" [label]="t('upcycling.public.message')"><textarea pTextarea formControlName="message" rows="4" maxlength="4000"></textarea></dw-field>
                        <!-- Left empty by people, filled by robots. -->
                        <input class="trap" type="text" formControlName="website" tabindex="-1" autocomplete="off" aria-hidden="true" />
                      </div>
                      <p class="dw-faint privacy">{{ t('upcycling.public.privacy', { company: p.company.name }) }}</p>
                      <div class="actions"><button pButton type="submit" [disabled]="busy()"><dw-icon>send</dw-icon>{{ t('upcycling.public.send') }}</button></div>
                    }
                  </form>
                }
              </section>
            }

            @if (p.products.length === 0) {
              <p class="dw-muted none">{{ t('upcycling.public.noProducts') }}</p>
            } @else {
              <div class="cards">
                @for (product of p.products; track product.id) {
                  <button type="button" class="card" (click)="open(product)">
                    <span class="photo">@if (product.photos[0]; as first) { <img [src]="photoUrl(first.ulid)" [alt]="product.title" loading="lazy" /> } @else { <dw-icon>image</dw-icon> }
                      @if (product.recycled_content_pct !== null) { <span class="badge"><dw-icon>recycling</dw-icon>{{ product.recycled_content_pct | dwNumber: 0 }} %</span> }</span>
                    <span class="body">
                      <strong>{{ product.title }}</strong>
                      <span class="price">{{ product.price ? (product.price | dwMoney: (product.currency ?? '')) : t('upcycling.public.onRequest') }}</span>
                      <span class="dw-faint small">{{ product.in_stock > 0 ? t('upcycling.public.inStock', { count: product.in_stock }) : t('upcycling.public.madeToOrder') }}</span>
                    </span>
                  </button>
                }
              </div>
            }

            <footer>
              @if (p.contact_email || p.contact_phone || p.company.website) {
                <p class="contact">
                  @if (p.contact_email) { <a [href]="'mailto:' + p.contact_email"><dw-icon>mail</dw-icon>{{ p.contact_email }}</a> }
                  @if (p.contact_phone) { <a [href]="'tel:' + p.contact_phone"><dw-icon>call</dw-icon>{{ p.contact_phone }}</a> }
                  @if (p.company.website) { <a [href]="p.company.website" target="_blank" rel="noopener"><dw-icon>language</dw-icon>{{ p.company.website }}</a> }
                </p>
              }
              <p class="dw-faint small">{{ t('upcycling.public.traced') }} · <img src="icons/icon.svg" alt="" width="14" height="14" /> DivaWaste</p>
            </footer>
          }
        </dw-state>
      </main>
    </ng-container>
  `,
  styles: `
    :host { display: block; min-height: 100dvh; background: var(--dw-bg, var(--dw-surface-2)); color: var(--dw-ink); --dw-control: 40px; }
    .bar { position: sticky; top: 0; z-index: 2; display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 12px max(16px, calc((100% - 1120px) / 2)); background: var(--dw-surface); border-block-end: 1px solid var(--dw-line-soft); }
    .who { display: flex; align-items: center; gap: 10px; font-weight: 650; font-size: 16px; min-inline-size: 0; } .who span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .logo { block-size: 32px; inline-size: auto; max-inline-size: 120px; object-fit: contain; }
    main { max-inline-size: 1120px; margin: 0 auto; padding: 24px 16px 40px; display: grid; gap: 24px; }
    .hero { display: grid; gap: 10px; padding: 28px; border-radius: var(--dw-radius-lg, 14px); background: linear-gradient(135deg, color-mix(in srgb, var(--dw-success) 14%, var(--dw-surface)), var(--dw-surface)); border: 1px solid var(--dw-line-soft); }
    .kicker { margin: 0; display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--dw-success); }
    .hero h1 { margin: 0; font-size: clamp(24px, 4vw, 34px); line-height: 1.15; letter-spacing: -0.02em; }
    .intro { margin: 0; max-inline-size: 70ch; white-space: pre-line; color: var(--dw-ink-2); font-size: 15px; line-height: 1.55; }
    .hero-foot { display: flex; flex-wrap: wrap; gap: 12px 20px; align-items: center; margin-block-start: 6px; }
    .saved { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; color: var(--dw-success); }
    .cards { display: grid; gap: 16px; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); }
    .card { all: unset; box-sizing: border-box; display: grid; grid-template-rows: auto 1fr; border-radius: var(--dw-radius-lg, 14px); overflow: hidden; background: var(--dw-surface); border: 1px solid var(--dw-line-soft); cursor: pointer; transition: transform .15s, box-shadow .15s; }
    .card:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgb(0 0 0 / .08); } .card:focus-visible { outline: 2px solid var(--dw-primary); outline-offset: 2px; }
    .photo { position: relative; display: grid; place-items: center; aspect-ratio: 1; overflow: hidden; background: var(--dw-surface-2, var(--dw-line-soft)); color: var(--dw-ink-3); } .photo > dw-icon { font-size: 40px; }
    .photo img { position: absolute; inset: 0; inline-size: 100%; block-size: 100%; object-fit: cover; display: block; }
    .badge { position: absolute; z-index: 1; inset-block-start: 10px; inset-inline-start: 10px; display: inline-flex; align-items: center; gap: 4px; padding: 3px 8px; border-radius: 999px; background: var(--dw-success); color: #fff; font-size: 12px; font-weight: 650; } .badge dw-icon { font-size: 14px; }
    .body { display: grid; gap: 4px; padding: 12px 14px 16px; align-content: start; } .body strong { font-size: 15px; line-height: 20px; }
    .price { font-weight: 650; font-variant-numeric: tabular-nums; } .price small { margin-inline-start: 6px; font-weight: 400; color: var(--dw-ink-3); font-size: 12.5px; }
    .small { font-size: 12.5px; }
    .detail { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 24px; padding: 20px; scroll-margin-top: 72px; }
    .gallery { display: grid; gap: 10px; align-content: start; }
    .main { position: relative; display: grid; place-items: center; aspect-ratio: 1; border-radius: var(--dw-radius); overflow: hidden; background: var(--dw-surface-2, var(--dw-line-soft)); color: var(--dw-ink-3); } .main dw-icon { font-size: 48px; }
    .main img { position: absolute; inset: 0; inline-size: 100%; block-size: 100%; object-fit: cover; }
    .thumbs { display: flex; gap: 8px; flex-wrap: wrap; } .thumbs button { all: unset; cursor: pointer; inline-size: 64px; block-size: 64px; border-radius: 8px; overflow: hidden; border: 2px solid transparent; } .thumbs button.on { border-color: var(--dw-primary); }
    .thumbs img { inline-size: 100%; block-size: 100%; object-fit: cover; }
    .info { display: grid; gap: 12px; align-content: start; } .info h2 { margin: 0; font-size: 22px; line-height: 28px; } .info .price { margin: 0; font-size: 20px; }
    .text { margin: 0; white-space: pre-line; color: var(--dw-ink-2); line-height: 1.55; }
    .facts { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; font-size: 14px; } .facts li { display: flex; gap: 8px; align-items: flex-start; } .facts dw-icon { font-size: 18px; color: var(--dw-success); flex: none; }
    .actions { display: flex; flex-wrap: wrap; gap: 8px; }
    .ask { grid-column: 1 / -1; display: grid; gap: 12px; padding-block-start: 16px; border-block-start: 1px solid var(--dw-line-soft); }
    .trap { position: absolute; inset-inline-start: -10000px; inline-size: 1px; block-size: 1px; opacity: 0; }
    .privacy { margin: 0; font-size: 12.5px; }
    .sent { display: flex; gap: 8px; align-items: center; margin: 0; color: var(--dw-success); font-weight: 600; }
    .none { text-align: center; padding: 24px; }
    footer { display: grid; gap: 8px; justify-items: center; text-align: center; padding-block-start: 8px; }
    .contact { margin: 0; display: flex; flex-wrap: wrap; gap: 8px 20px; justify-content: center; } .contact a { display: inline-flex; align-items: center; gap: 6px; color: var(--dw-ink-2); text-decoration: none; } .contact a:hover { color: var(--dw-primary); }
    footer img { vertical-align: -2px; }
    .gone { display: grid; justify-items: center; text-align: center; gap: 8px; padding: 60px 16px; } .gone dw-icon { font-size: 48px; color: var(--dw-ink-3); }
    @media (max-width: 760px) { .detail { grid-template-columns: minmax(0, 1fr); padding: 16px; } .hero { padding: 20px; } }
  `,
})
export class PublicCataloguePage {
  readonly token = input.required<string>();
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly locale = inject(Locale);
  private readonly title = inject(Title);
  private readonly transloco = inject(TranslocoService);

  protected readonly page = signal<PublicCatalogue | undefined>(undefined);
  protected readonly failed = signal<unknown>(null);
  protected readonly missing = signal(false);
  /** The product shown in full: undefined none, null a question on the whole catalogue. */
  protected readonly selected = signal<PublicProduct | null | undefined>(undefined);
  protected readonly asking = signal(false);
  protected readonly sent = signal(false);
  protected readonly busy = signal(false);
  protected readonly photo = signal(0);
  protected readonly base = computed(() => `/api/v1/public/catalogue/${this.token()}`);
  protected readonly totalKg = computed(() => (this.page()?.products ?? []).reduce((sum, product) => sum + Number(product.upcycled_kg), 0));
  protected readonly form = inject(FormBuilder).nonNullable.group({
    name: ['', Validators.required],
    company: [''],
    email: ['', [Validators.required, Validators.email]],
    phone: [''],
    quantity: [null as number | null, Validators.min(1)],
    message: [''],
    website: [''],
  });

  constructor() {
    // The names of the waste types follow the language of the page.
    effect(() => {
      this.locale.lang();
      this.load();
    });
  }

  protected photoUrl(ulid: string): string {
    return `${this.base()}/photos/${ulid}`;
  }

  protected load(): void {
    this.failed.set(null);
    this.api.get<PublicCatalogue>(`public/catalogue/${this.token()}`, { lang: this.locale.lang() }).subscribe({
      next: (page) => {
        this.page.set(page);
        // The tab says whose catalogue it is.
        this.title.setTitle(`${page.title || this.transloco.translate('upcycling.public.defaultTitle', { company: page.company.name })} — ${page.company.name}`);
        const shown = this.selected();
        if (shown) {
          this.selected.set(page.products.find((product) => product.id === shown.id));
        }
      },
      error: (error) => (error?.status === 404 ? this.missing.set(true) : this.failed.set(error)),
    });
  }

  protected open(product: PublicProduct): void {
    this.selected.set(product);
    this.photo.set(0);
    this.asking.set(false);
    this.scroll();
  }

  protected ask(product: PublicProduct | null): void {
    this.selected.set(product);
    this.asking.set(true);
    this.sent.set(false);
    if (product?.min_quantity && !this.form.controls.quantity.value) {
      this.form.controls.quantity.setValue(product.min_quantity);
    }
    this.scroll();
  }

  protected close(): void {
    this.selected.set(undefined);
    this.asking.set(false);
  }

  protected async send(): Promise<void> {
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }
    this.busy.set(true);
    const value = this.form.getRawValue();
    try {
      await firstValueFrom(this.api.post(`public/catalogue/${this.token()}/requests`, {
        ...value, product: this.selected()?.id ?? null, quantity: this.selected() ? value.quantity : null, lang: this.locale.lang(),
      }));
      this.sent.set(true);
      this.form.reset();
    } catch (error) {
      if (!this.toast.applyValidation(this.form, error)) {
        this.toast.error(error);
      }
    } finally {
      this.busy.set(false);
    }
  }

  private scroll(): void {
    setTimeout(() => document.getElementById('detail')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
  }
}
