import { ChangeDetectionStrategy, Component, DestroyRef, booleanAttribute, computed, effect, forwardRef, inject, input, model, output, signal, untracked } from '@angular/core';
import { takeUntilDestroyed, toObservable } from '@angular/core/rxjs-interop';
import { ControlValueAccessor, FormsModule, NG_VALUE_ACCESSOR } from '@angular/forms';
import { TranslocoDirective } from '@jsverse/transloco';
import { Select, SelectFilterEvent } from 'primeng/select';
import { catchError, combineLatest, debounceTime, distinctUntilChanged, filter, map, of, switchMap, tap } from 'rxjs';

import { Api, Query } from '../core/api/api';
import { FieldComponent } from './field';

/** Rows shown at a time: the search narrows them, the server does the searching. */
const SHOWN = 30;

interface Row {
  ulid: string;
}
/** A row as the page knows it (a material, an order…): the template gives it to its own typed functions. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type PageRow = any;

/**
 * A choice among rows the server holds by the thousand (materials, articles, orders, clients…): the first ones
 * when it opens, then the ones that match what is typed, asked to the server as it is typed. The row of the value
 * is fetched on its own (`ids[]`), so the choice shows its name whatever page it is on; `picked` gives that row
 * (chosen, or fetched for the value given), for the forms that need more than its id.
 *
 *   <dw-lookup formControlName="article" path="production/articles" [label]="articleLabel" (picked)="article.set($event)" />
 */
@Component({
  selector: 'dw-lookup',
  imports: [FormsModule, Select, TranslocoDirective],
  changeDetection: ChangeDetectionStrategy.OnPush,
  providers: [{ provide: NG_VALUE_ACCESSOR, useExisting: forwardRef(() => LookupComponent), multi: true }],
  template: `
    <ng-container *transloco="let t">
      <p-select [options]="options()" optionLabel="label" optionValue="value" optionDisabled="disabled" [ngModel]="value()" (ngModelChange)="set($event)"
        [placeholder]="placeholder()" [filter]="true" filterBy="match" (onFilter)="search($event)" [showClear]="clearable() && !!value()" [disabled]="off()"
        [fluid]="true" [ariaLabel]="ariaLabel() || placeholder()" [ariaLabelledBy]="labelledBy" [resetFilterOnHide]="true" [autoOptionFocus]="false"
        [loading]="loading()" [emptyFilterMessage]="loading() ? t('lookup.searching') : t('lookup.none')" [emptyMessage]="loading() ? t('lookup.searching') : t('lookup.none')"
        scrollHeight="300px" (onShow)="open()" (onHide)="touched()">
        <ng-template #item let-option>
          <span class="item" [class.first]="option.preferred">{{ option.label }}</span>
        </ng-template>
        <ng-template #footer>
          @if (more() > 0) {
            <p class="more">{{ t('lookup.more', { shown: shown(), total: total() }) }}</p>
          }
        </ng-template>
      </p-select>
    </ng-container>
  `,
  styles: `
    :host { display: block; min-width: 0; }
    .item.first { font-weight: 600; }
    .more { margin: 0; padding: 8px 12px; border-block-start: 1px solid var(--dw-line-soft); font-size: 12px; color: var(--dw-ink-2); }
  `,
  host: { class: 'dw-select', '[class.has-value]': '!!value()' },
})
export class LookupComponent implements ControlValueAccessor {
  private readonly api = inject(Api);

  /** The list of the API (`production/materials`…): it must take `search`, `ids[]` and `per_page`. */
  readonly path = input.required<string>();
  /** Filters of the list, kept whatever is typed (`{ kind: 'all' }`, `{ supplier: … }`). */
  readonly query = input<Query>({});
  readonly label = input.required<(row: PageRow) => string>();
  /** Rows listed first, in bold (the materials of the lot's OF…). */
  readonly preferred = input<string[]>([]);
  /** Rows that may not be chosen (shown, greyed). */
  readonly disable = input<((row: PageRow) => boolean) | null>(null);
  readonly value = model<string | null>(null);
  readonly placeholder = input('');
  readonly disabled = input(false, { transform: booleanAttribute });
  readonly clearable = input(false, { transform: booleanAttribute });
  readonly ariaLabel = input('');
  /** The row of the value: the one chosen, or fetched for the value given; null when cleared. */
  readonly picked = output<PageRow | null>();

  protected readonly labelledBy = inject(FieldComponent, { optional: true })?.labelId;

  private readonly term = signal('');
  private readonly opened = signal(false);
  private readonly results = signal<Row[]>([]);
  protected readonly total = signal(0);
  protected readonly loading = signal(false);
  /** Every row met so far, by id: what the value and the preferred rows are read from. */
  private readonly known = signal<Record<string, Row>>({});
  private readonly preferredRows = computed(() => this.preferred().map((ulid) => this.known()[ulid]).filter((row): row is Row => !!row));

  protected readonly options = computed(() => {
    const label = this.label();
    const disable = this.disable();
    const term = this.term();
    const value = this.value();
    const first = new Set(this.preferred());
    const needle = term.toLowerCase();
    // The preferred rows that match what is typed, then the server's answer; the chosen row stays listed.
    const preferred = this.preferredRows().filter((row) => !needle || label(row).toLowerCase().includes(needle));
    const chosen = value ? this.known()[value] : undefined;
    const rows = [...preferred, ...this.results().filter((row) => !first.has(row.ulid))];
    if (chosen && !rows.some((row) => row.ulid === chosen.ulid)) {
      rows.unshift(chosen);
    }

    // `match` is what was typed: the server already searched, the list must not search again.
    return rows.map((row) => ({ value: row.ulid, label: label(row), disabled: disable ? disable(row) : false, preferred: first.has(row.ulid), match: term }));
  });
  protected readonly shown = computed(() => this.results().length);
  protected readonly more = computed(() => this.total() - this.results().length);

  private readonly disabledByForm = signal(false);
  protected readonly off = computed(() => this.disabled() || this.disabledByForm());

  private onChange: (value: string | null) => void = () => undefined;
  protected touched: () => void = () => undefined;

  constructor() {
    const destroy = inject(DestroyRef);

    // The rows of what is typed, once the list is opened (a form with several of them asks nothing until then).
    combineLatest([toObservable(this.term).pipe(debounceTime(250), distinctUntilChanged()), toObservable(this.query), toObservable(this.path), toObservable(this.opened)])
      .pipe(
        filter(([, , , opened]) => opened),
        tap(() => this.loading.set(true)),
        switchMap(([term, query, path]) => this.api.list<Row>(path, { ...query, search: term.trim() || undefined, per_page: SHOWN }).pipe(catchError(() => of(null)))),
        takeUntilDestroyed(destroy),
      )
      .subscribe((page) => {
        this.loading.set(false);
        if (page) {
          this.remember(page.data);
          this.results.set(page.data);
          this.total.set(page.meta?.total ?? page.data.length);
        }
      });

    // The rows of the value and of the preferred ones that are not known yet: fetched by their ids.
    combineLatest([toObservable(this.value), toObservable(this.preferred), toObservable(this.path), toObservable(this.query)])
      .pipe(
        map(([value, preferred, path, query]) => ({ path, query, ids: [...new Set([value, ...preferred])].filter((ulid): ulid is string => !!ulid && !untracked(this.known)[ulid]) })),
        filter(({ ids }) => ids.length > 0),
        switchMap(({ path, query, ids }) => this.api.list<Row>(path, { ...query, ids, per_page: ids.length }).pipe(catchError(() => of(null)))),
        takeUntilDestroyed(destroy),
      )
      .subscribe((page) => page && this.remember(page.data));

    // Who reads the chosen row learns it as soon as it is known.
    let last: Row | null | undefined;
    effect(() => {
      const value = this.value();
      const row = value ? (this.known()[value] ?? undefined) : null;
      if (row !== undefined && row !== last) {
        last = row;
        untracked(() => this.picked.emit(row));
      }
    });
  }

  /** The row given back by a form after a save (a new material…): known without asking the server. */
  add(row: Row): void {
    this.remember([row]);
  }

  protected open(): void {
    this.opened.set(true);
  }

  protected search(event: SelectFilterEvent): void {
    this.term.set(event.filter ?? '');
  }

  protected set(next: string | null): void {
    const value = next || null;
    this.value.set(value);
    this.onChange(value);
  }

  private remember(rows: Row[]): void {
    if (rows.length > 0) {
      this.known.update((known) => ({ ...known, ...Object.fromEntries(rows.map((row) => [row.ulid, row])) }));
    }
  }

  writeValue(value: string | null): void {
    this.value.set(value || null);
  }

  registerOnChange(fn: (value: string | null) => void): void {
    this.onChange = fn;
  }

  registerOnTouched(fn: () => void): void {
    this.touched = fn;
  }

  setDisabledState(disabled: boolean): void {
    this.disabledByForm.set(disabled);
  }
}
