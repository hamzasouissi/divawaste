import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, input, signal } from '@angular/core';
import { TranslocoDirective } from '@jsverse/transloco';
import { ButtonDirective } from 'primeng/button';
import { Observable, Subscription } from 'rxjs';

import { Page } from '../core/api/api';
import { IconComponent } from './icon';

/**
 * Rows read a page at a time and added below the ones shown ("show more"): for a list someone ticks rows in (the
 * lots of a pickup), where changing page would hide what is ticked. Must be created in an injection context.
 */
export class MoreRows<T> {
  readonly rows = signal<T[]>([]);
  readonly total = signal(0);
  readonly loading = signal(false);
  readonly error = signal<unknown>(null);
  /** Rows the server holds beyond those shown. */
  readonly remaining = computed(() => Math.max(0, this.total() - this.rows().length));

  private page = 0;
  private request: Subscription | null = null;

  /** `onPage`: what a page brought, and its number (a selection to restore, a page more to read…). */
  constructor(private readonly loader: (page: number) => Observable<Page<T>>, private readonly onPage: (rows: T[], page: number) => void = () => undefined) {
    inject(DestroyRef).onDestroy(() => this.request?.unsubscribe());
  }

  /** From the first page again (another site, other filters). */
  reset(): void {
    this.request?.unsubscribe();
    this.page = 0;
    this.rows.set([]);
    this.total.set(0);
    this.more();
  }

  more(): void {
    this.request?.unsubscribe();
    this.loading.set(true);
    this.error.set(null);
    const page = this.page + 1;
    this.request = this.loader(page).subscribe({
      next: (result) => {
        this.page = page;
        this.rows.update((rows) => (page === 1 ? result.data : [...rows, ...result.data]));
        this.total.set(result.meta?.total ?? this.rows().length);
        this.loading.set(false);
        this.onPage(result.data, page);
      },
      error: (error: unknown) => {
        this.error.set(error);
        this.loading.set(false);
      },
    });
  }
}

/** The "show more" line under such a list: how many are left, and a button for the next page. */
@Component({
  selector: 'dw-more-rows',
  imports: [TranslocoDirective, ButtonDirective, IconComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *transloco="let t">
      @if (list().remaining() > 0) {
        <div class="more">
          <span>{{ t('common.shownOf', { shown: list().rows().length, total: list().total() }) }}</span>
          <button pButton text type="button" [disabled]="list().loading()" (click)="list().more()">
            <dw-icon>expand_more</dw-icon>{{ t('common.showMore', { count: Math.min(step(), list().remaining()) }) }}
          </button>
        </div>
      }
    </ng-container>
  `,
  styles: `
    .more { display: flex; align-items: center; justify-content: space-between; gap: var(--dw-3); flex-wrap: wrap; padding: 6px var(--dw-3);
      border-block-start: 1px solid var(--dw-line-soft); font-size: 12px; color: var(--dw-ink-2); font-variant-numeric: tabular-nums; }
  `,
})
export class MoreRowsComponent {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  readonly list = input.required<MoreRows<any>>();
  /** Rows a page brings. */
  readonly step = input(100);
  protected readonly Math = Math;
}
