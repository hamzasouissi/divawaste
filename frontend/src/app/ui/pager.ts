import { ChangeDetectionStrategy, Component, input, model } from '@angular/core';
import { TranslocoDirective } from '@jsverse/transloco';
import { Paginator, PaginatorState } from 'primeng/paginator';

/**
 * Pages of a list the page already holds (the received lots of a material, its history): shown under the table
 * once the list is longer than a page, like the paginator of `dw-data-table`.
 *
 *   @for (lot of lots.slice(page() * 25, page() * 25 + 25); …)   <dw-pager [total]="lots.length" [(page)]="page" />
 */
@Component({
  selector: 'dw-pager',
  imports: [TranslocoDirective, Paginator],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      @if (total() > size()) {
        <div class="foot">
          <span class="range">{{ t('paginator.range', { from: page() * size() + 1, to: Math.min(total(), (page() + 1) * size()), total: total() }) }}</span>
          <p-paginator [first]="page() * size()" [rows]="size()" [totalRecords]="total()" [pageLinkSize]="5" (onPageChange)="change($event)" [attr.aria-label]="t('common.pagination')" />
        </div>
      }
    </ng-container>
  `,
  styles: `
    .foot { display: flex; align-items: center; justify-content: space-between; gap: var(--dw-3); flex-wrap: wrap; min-height: 40px; padding: 4px var(--dw-3);
      border-block-start: 1px solid var(--dw-line-soft); font-size: 12px; color: var(--dw-ink-2); }
    .range { font-variant-numeric: tabular-nums; }
  `,
})
export class PagerComponent {
  readonly total = input.required<number>();
  readonly size = input(25);
  /** From 0. */
  readonly page = model(0);
  protected readonly Math = Math;

  protected change(state: PaginatorState): void {
    this.page.set(state.page ?? 0);
  }
}
