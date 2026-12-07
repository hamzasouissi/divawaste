<?php

namespace App\Modules\Common\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * One page of rows already read, in the answer shape of every list of the API (`data`, then `meta` with the page,
 * its size, the total and the last page). For the lists whose rows are worked out in PHP before they can be filtered
 * or ordered (the state of a contract, the score of a provider): a few hundred rows at most, read whole, sent a page
 * at a time.
 */
final class Pages
{
    /**
     * @param  Collection<int, mixed>  $rows
     * @return array{data: Collection<int, mixed>, meta: array{current_page: int, per_page: int, total: int, last_page: int}}
     */
    public static function of(Collection $rows, Request $request, int $default = 25, int $max = 200): array
    {
        $perPage = max(1, min((int) $request->integer('per_page', $default), $max));
        $total = $rows->count();
        $last = max(1, (int) ceil($total / $perPage));
        $page = max(1, (int) $request->integer('page', 1));

        return [
            'data' => $rows->forPage($page, $perPage)->values(),
            'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $last],
        ];
    }
}
