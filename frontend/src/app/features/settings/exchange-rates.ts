import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { TranslocoDirective } from '@jsverse/transloco';
import { ButtonDirective } from 'primeng/button';
import { InputText } from 'primeng/inputtext';
import { firstValueFrom } from 'rxjs';

import { Api } from '../../core/api/api';
import { Session } from '../../core/auth/session';
import { Toast } from '../../core/feedback/toast';
import { DatePipe } from '../../core/format/pipes';
import { Confirm } from '../../ui/confirm';
import { DateComponent } from '../../ui/date';
import { FIELD } from '../../ui/field';
import { IconComponent } from '../../ui/icon';
import { PageHeaderComponent } from '../../ui/page';
import { SELECT } from '../../ui/select';

interface ExchangeRate {
  ulid: string;
  base_currency: string;
  quote_currency: string;
  rate: string;
  valid_from: string;
  source: 'manual' | 'import';
}

interface Rates {
  data: ExchangeRate[];
  meta: { currency: string; currencies: string[] };
}

/**
 * The company's exchange rates: a purchase, a sale or an expense in another currency counts in the company's at the
 * rate of its date (the latest rate of its pair from that day or before). An ERP sends its own; one typed here for the
 * same day is kept over it.
 */
@Component({
  imports: [FormsModule, TranslocoDirective, ButtonDirective, InputText, ...FIELD, ...SELECT, DateComponent, IconComponent, PageHeaderComponent, DatePipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      <dw-page-header [title]="t('exchangeRates.title')" [subtitle]="t('exchangeRates.subtitle', { currency: currency() })" back="/settings" [backLabel]="t('nav.settings')" />

      @if (canEdit) {
        <section class="dw-panel">
          <h2 class="dw-h3">{{ t(editing() ? 'exchangeRates.edit' : 'exchangeRates.new') }}</h2>
          <form class="new" (submit)="$event.preventDefault(); save()">
            <span class="one">1</span>
            <dw-field [label]="t('exchangeRates.base')">
              <dw-select name="base" [(ngModel)]="form.base_currency" [ariaLabel]="t('exchangeRates.base')">@for (code of currencies(); track code) { <dw-option [value]="code" [label]="code" /> }</dw-select>
            </dw-field>
            <span class="eq">=</span>
            <dw-field [label]="t('exchangeRates.rate')"><input pInputText name="rate" inputmode="decimal" [(ngModel)]="form.rate" required /></dw-field>
            <dw-field [label]="t('exchangeRates.quote')">
              <dw-select name="quote" [(ngModel)]="form.quote_currency" [ariaLabel]="t('exchangeRates.quote')">@for (code of currencies(); track code) { <dw-option [value]="code" [label]="code" /> }</dw-select>
            </dw-field>
            <dw-field [label]="t('exchangeRates.validFrom')"><dw-date name="valid_from" [(ngModel)]="form.valid_from" /></dw-field>
            <div class="actions">
              <button pButton type="submit" [disabled]="busy() || !ready()"><dw-icon>{{ editing() ? 'check' : 'add' }}</dw-icon>{{ t(editing() ? 'common.save' : 'exchangeRates.add') }}</button>
              @if (editing()) { <button pButton text type="button" (click)="reset()">{{ t('common.cancel') }}</button> }
            </div>
          </form>
          <p class="dw-faint">{{ t('exchangeRates.hint') }}</p>
        </section>
      }

      <section class="dw-panel">
        <table class="plain">
          <thead><tr><th>{{ t('exchangeRates.pair') }}</th><th>{{ t('exchangeRates.inverse') }}</th><th>{{ t('exchangeRates.validFrom') }}</th><th>{{ t('exchangeRates.source') }}</th><th></th></tr></thead>
          <tbody>
            @for (rate of rates(); track rate.ulid) {
              <tr>
                <td><strong>1 {{ rate.base_currency }} = {{ rate.rate }} {{ rate.quote_currency }}</strong></td>
                <td class="dw-faint">1 {{ rate.quote_currency }} = {{ inverse(rate) }} {{ rate.base_currency }}</td>
                <td>{{ rate.valid_from | dwDate }}</td>
                <td><span class="dw-chip">{{ t('exchangeRates.sources.' + rate.source) }}</span></td>
                <td class="dw-num">
                  @if (canEdit) {
                    <button pButton text type="button" (click)="edit(rate)" [attr.aria-label]="t('common.edit')"><dw-icon>edit</dw-icon></button>
                    <button pButton text severity="danger" type="button" (click)="remove(rate)" [attr.aria-label]="t('common.delete')"><dw-icon>delete</dw-icon></button>
                  }
                </td>
              </tr>
            } @empty {
              <tr><td colspan="5" class="dw-faint">{{ t('exchangeRates.none', { currency: currency() }) }}</td></tr>
            }
          </tbody>
        </table>
      </section>
    </ng-container>
  `,
  styles: `
    :host { display: grid; gap: var(--dw-4); }
    .new { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; margin-block: var(--dw-2); }
    .new dw-field { flex: 0 1 150px; } .new dw-field:nth-of-type(2) { flex: 0 1 140px; }
    .one, .eq { font-size: 18px; font-weight: 600; padding-block-end: 9px; color: var(--dw-ink-2); }
    .actions { display: flex; gap: 6px; }
    table { width: 100%; } th { text-align: start; font-size: 12px; color: var(--dw-ink-3); font-weight: 600; } td, th { padding: 8px 6px; border-block-end: 1px solid var(--dw-line-soft); }
    @media (max-width: 640px) { th:nth-child(2), td:nth-child(2) { display: none; } }
  `,
})
export class ExchangeRatesPage {
  private readonly api = inject(Api);
  private readonly toast = inject(Toast);
  private readonly confirm = inject(Confirm);
  protected readonly canEdit = inject(Session).can('company.update');
  protected readonly rates = signal<ExchangeRate[]>([]);
  protected readonly currency = signal('');
  protected readonly currencies = signal<string[]>([]);
  protected readonly busy = signal(false);
  protected readonly editing = signal<ExchangeRate | null>(null);
  protected form = this.blank();

  constructor() {
    this.load();
  }

  private blank(): { base_currency: string; quote_currency: string; rate: string; valid_from: string } {
    return { base_currency: '', quote_currency: this.currency?.() ?? '', rate: '', valid_from: new Date().toISOString().slice(0, 10) };
  }

  /** Two different currencies, a rate above 0, a day. */
  protected ready(): boolean {
    const rate = Number(this.form.rate.replace(',', '.'));
    return !!this.form.base_currency && !!this.form.quote_currency && this.form.base_currency !== this.form.quote_currency && rate > 0 && !!this.form.valid_from;
  }

  private load(): void {
    this.api.raw<Rates>('company/exchange-rates').subscribe({
      next: (body) => {
        this.rates.set(body.data);
        this.currency.set(body.meta.currency);
        this.currencies.set(body.meta.currencies);
        if (!this.editing() && !this.form.quote_currency) {
          this.form = { ...this.form, quote_currency: body.meta.currency };
        }
      },
      error: (error: unknown) => this.toast.error(error),
    });
  }

  /** 1 quote = ? base, to read the pair the other way. */
  protected inverse(rate: ExchangeRate): string {
    const value = 1 / Number(rate.rate);
    return Number.isFinite(value) ? String(+value.toPrecision(6)) : '—';
  }

  protected edit(rate: ExchangeRate): void {
    this.editing.set(rate);
    this.form = { base_currency: rate.base_currency, quote_currency: rate.quote_currency, rate: rate.rate, valid_from: rate.valid_from };
  }

  protected reset(): void {
    this.editing.set(null);
    this.form = this.blank();
  }

  protected async save(): Promise<void> {
    const body = { ...this.form, rate: this.form.rate.replace(',', '.').trim() };
    this.busy.set(true);
    try {
      const editing = this.editing();
      await firstValueFrom(editing ? this.api.put(`company/exchange-rates/${editing.ulid}`, body) : this.api.post('company/exchange-rates', body));
      this.toast.success('exchangeRates.saved');
      this.reset();
      this.load();
    } catch (error) {
      this.toast.error(error);
    } finally {
      this.busy.set(false);
    }
  }

  protected async remove(rate: ExchangeRate): Promise<void> {
    if (!(await this.confirm.ask({ title: this.toast.text('exchangeRates.deleteConfirm', { pair: `${rate.base_currency} → ${rate.quote_currency}` }),
      message: this.toast.text('exchangeRates.deleteHint'), danger: true, confirmLabel: this.toast.text('common.delete') }))) {
      return;
    }
    this.api.delete(`company/exchange-rates/${rate.ulid}`).subscribe({ next: () => this.load(), error: (error: unknown) => this.toast.error(error) });
  }
}
