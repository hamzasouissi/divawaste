<?php

namespace App\Modules\Tenancy\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Converts amounts into one currency (the company's) at the rates the company keeps.
 *
 * The rate of a day is the latest of the pair from that day or before; a day before the first rate takes the first one
 * (the nearest known). A pair is read both ways: a rate EUR → TND converts dinars into euros too. Without a rate, nothing
 * is converted: null, and the caller leaves the amount out and says so.
 */
final class ExchangeRates
{
    /** @var array<string, list<array{on: string, rate: string}>> "FROM>TO" => rates oldest first */
    private array $pairs = [];

    /**
     * @param  Collection<int, object>  $rates  rows of exchange_rates (base_currency_code, quote_currency_code, rate, valid_from)
     */
    public function __construct(public readonly string $currency, Collection $rates)
    {
        foreach ($rates->sortBy('valid_from') as $row) {
            $rate = (string) $row->rate;
            if (bccomp($rate, '0', 8) <= 0) {
                continue;
            }
            $on = substr((string) $row->valid_from, 0, 10);
            $this->pairs["{$row->base_currency_code}>{$row->quote_currency_code}"][] = ['on' => $on, 'rate' => bcadd($rate, '0', 10)];
            $this->pairs["{$row->quote_currency_code}>{$row->base_currency_code}"][] = ['on' => $on, 'rate' => bcdiv('1', $rate, 10)];
        }
    }

    public static function forCompany(int $companyId): self
    {
        $currency = (string) DB::table('companies')->where('id', $companyId)->value('currency_code');
        $rates = DB::table('exchange_rates')->where('company_id', $companyId)->get(['base_currency_code', 'quote_currency_code', 'rate', 'valid_from']);

        return new self($currency, $rates);
    }

    /**
     * How many units of the company's currency one unit of $from is worth on $on (any date string), or null.
     */
    public function rate(?string $from, ?string $on = null): ?string
    {
        if ($from === null || $from === '' || $from === $this->currency) {
            return '1';
        }
        $list = $this->pairs["{$from}>{$this->currency}"] ?? null;
        if ($list === null) {
            return null;
        }
        $day = $on === null ? null : substr($on, 0, 10);
        $picked = $list[0]['rate'];
        foreach ($list as $entry) {
            if ($day !== null && $entry['on'] > $day) {
                break;
            }
            $picked = $entry['rate'];
        }

        return $picked;
    }

    /** $amount in $from, in the company's currency on $on; null when there is no rate. */
    public function convert(?string $amount, ?string $from, ?string $on = null, int $scale = 6): ?string
    {
        if ($amount === null) {
            return null;
        }
        $rate = $this->rate($from, $on);

        return $rate === null ? null : bcmul($amount, $rate, $scale);
    }

    /** Whether an amount in $from is counted as it is (no conversion). */
    public function isOwn(?string $from): bool
    {
        return $from === null || $from === '' || $from === $this->currency;
    }

    /** @return list<string> the currencies it can convert from */
    public function known(): array
    {
        return array_values(array_unique(array_map(fn (string $key) => explode('>', $key)[0], array_filter(array_keys($this->pairs), fn (string $key) => str_ends_with($key, '>'.$this->currency)))));
    }
}
