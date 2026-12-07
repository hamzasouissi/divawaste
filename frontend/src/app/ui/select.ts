import { ChangeDetectionStrategy, Component, booleanAttribute, computed, contentChildren, forwardRef, inject, input, model, signal } from '@angular/core';
import { ControlValueAccessor, FormsModule, NG_VALUE_ACCESSOR } from '@angular/forms';
import { MultiSelect } from 'primeng/multiselect';
import { Select } from 'primeng/select';

import { FieldComponent } from './field';
import { LookupComponent } from './lookup';

/** One choice of a `dw-select`. An option whose value is empty (`''` or `null`) is the "no choice" entry. */
@Component({ selector: 'dw-option', changeDetection: ChangeDetectionStrategy.OnPush, template: '', host: { hidden: '' } })
export class OptionComponent {
  readonly value = input<unknown>(null);
  readonly label = input.required<string, string | number>({ transform: (value) => String(value) });
  readonly disabled = input(false, { transform: booleanAttribute });
  /** For a choice of colours: the tint shown before the label (`null` = a colour without a tint). */
  readonly swatch = input<string | null | undefined>(undefined);
}

const SEARCH_FROM = 8;
const isEmpty = (value: unknown): boolean => value === null || value === undefined || value === '';

/**
 * Selector of the product (PrimeNG Select / MultiSelect). Options are declared in the template, next to the
 * translation that names them. A search box appears as soon as the list is long, the "no choice" option becomes
 * the placeholder with a clear button, and the control looks the same in a form and in a filter bar.
 *
 *   <dw-select formControlName="zone"><dw-option [value]="zone.ulid" [label]="zone.name" /></dw-select>
 */
@Component({
  selector: 'dw-select',
  imports: [FormsModule, Select, MultiSelect],
  changeDetection: ChangeDetectionStrategy.OnPush,
  providers: [{ provide: NG_VALUE_ACCESSOR, useExisting: forwardRef(() => SelectComponent), multi: true }],
  template: `
    @if (multiple() && swatched()) {
      <p-multiselect [options]="items()" optionLabel="label" optionValue="value" optionDisabled="disabled" [ngModel]="list()" (ngModelChange)="set($event)"
        [placeholder]="hint()" [filter]="searchable()" [showHeader]="searchable()" [showToggleAll]="false" [maxSelectedLabels]="2" [showClear]="clearable() && list().length > 0"
        [disabled]="off()" [fluid]="true" [ariaLabel]="ariaLabel() || hint()" [ariaLabelledBy]="labelledBy" [resetFilterOnHide]="true" scrollHeight="280px" (onPanelHide)="touched()">
        <ng-template #item let-option><span class="tinted"><span class="tint" [class.none]="!option.swatch" [style.background]="option.swatch || null"></span>{{ option.label }}</span></ng-template>
      </p-multiselect>
    } @else if (multiple()) {
      <p-multiselect [options]="items()" optionLabel="label" optionValue="value" optionDisabled="disabled" [ngModel]="list()" (ngModelChange)="set($event)"
        [placeholder]="hint()" [filter]="searchable()" [showHeader]="searchable()" [showToggleAll]="false" [maxSelectedLabels]="2" [showClear]="clearable() && list().length > 0"
        [disabled]="off()" [fluid]="true" [ariaLabel]="ariaLabel() || hint()" [ariaLabelledBy]="labelledBy" [resetFilterOnHide]="true" scrollHeight="280px" (onPanelHide)="touched()" />
    } @else if (swatched()) {
      <p-select [options]="items()" optionLabel="label" optionValue="value" optionDisabled="disabled" [ngModel]="value()" (ngModelChange)="set($event)"
        [placeholder]="hint()" [filter]="searchable()" [showClear]="canClear()" [disabled]="off()" [fluid]="true" [ariaLabel]="ariaLabel() || hint()"
        [ariaLabelledBy]="labelledBy" [resetFilterOnHide]="true" [autoOptionFocus]="false" scrollHeight="280px" (onHide)="touched()">
        <ng-template #item let-option><span class="tinted"><span class="tint" [class.none]="!option.swatch" [style.background]="option.swatch || null"></span>{{ option.label }}</span></ng-template>
        <ng-template #selectedItem let-option><span class="tinted"><span class="tint" [class.none]="!option.swatch" [style.background]="option.swatch || null"></span>{{ option.label }}</span></ng-template>
      </p-select>
    } @else {
      <p-select [options]="items()" optionLabel="label" optionValue="value" optionDisabled="disabled" [ngModel]="value()" (ngModelChange)="set($event)"
        [placeholder]="hint()" [filter]="searchable()" [showClear]="canClear()" [disabled]="off()" [fluid]="true" [ariaLabel]="ariaLabel() || hint()"
        [ariaLabelledBy]="labelledBy" [resetFilterOnHide]="true" [autoOptionFocus]="false" scrollHeight="280px" (onHide)="touched()" />
    }
    <ng-content />
  `,
  styles: `
    :host { display: block; min-width: 0; }
    .tinted { display: inline-flex; align-items: center; gap: 8px; min-width: 0; }
    .tint { flex: none; width: 14px; height: 14px; border-radius: 4px; border: 1px solid var(--dw-line); }
    .tint.none { background: repeating-linear-gradient(45deg, var(--dw-surface-2) 0 3px, var(--dw-surface) 3px 6px); }
  `,
  host: { class: 'dw-select', '[class.has-value]': 'filled()' },
})
export class SelectComponent<T = unknown> implements ControlValueAccessor {
  readonly value = model<T>(null as T);
  readonly multiple = input(false, { transform: booleanAttribute });
  readonly placeholder = input('');
  readonly disabled = input(false, { transform: booleanAttribute });
  /** Shows a clear button (always the case when the options include a "no choice" entry). */
  readonly clearable = input(false, { transform: booleanAttribute });
  readonly ariaLabel = input('');

  protected readonly labelledBy = inject(FieldComponent, { optional: true })?.labelId;

  private readonly options = contentChildren(OptionComponent);
  private readonly blank = computed(() => this.options().find((option) => isEmpty(option.value())));
  protected readonly items = computed(() => this.options().filter((option) => !isEmpty(option.value())).map((option) => ({ label: option.label(), value: option.value(), disabled: option.disabled(), swatch: option.swatch() })));
  /** A list of colours shows each tint next to its name. */
  protected readonly swatched = computed(() => this.options().some((option) => option.swatch() !== undefined));
  protected readonly hint = computed(() => this.placeholder() || this.blank()?.label() || '');
  protected readonly searchable = computed(() => this.items().length > SEARCH_FROM);
  protected readonly list = computed(() => (Array.isArray(this.value()) ? (this.value() as unknown[]) : []));
  protected readonly filled = computed(() => (this.multiple() ? this.list().length > 0 : !isEmpty(this.value())));
  protected readonly canClear = computed(() => (this.clearable() || this.blank() !== undefined) && this.filled());

  private readonly disabledByForm = signal(false);
  protected readonly off = computed(() => this.disabled() || this.disabledByForm());

  private onChange: (value: unknown) => void = () => undefined;
  protected touched: () => void = () => undefined;

  protected set(next: unknown): void {
    // Clearing gives back the value of the "no choice" option, so a form keeps the type it started with.
    const value = this.multiple() ? (next ?? []) : isEmpty(next) ? (this.blank()?.value() ?? null) : next;
    this.value.set(value as T);
    this.onChange(value);
  }

  writeValue(value: unknown): void {
    this.value.set(value as T);
  }

  registerOnChange(fn: (value: unknown) => void): void {
    this.onChange = fn;
  }

  registerOnTouched(fn: () => void): void {
    this.touched = fn;
  }

  setDisabledState(disabled: boolean): void {
    this.disabledByForm.set(disabled);
  }
}

/** The selector, its options, and the selector that searches the server as it is typed. */
export const SELECT = [SelectComponent, OptionComponent, LookupComponent] as const;
