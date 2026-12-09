<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Audit\Models\Concerns\Auditable;
use App\Modules\Common\Models\Concerns\HasPublicUlid;
use App\Modules\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * `1 base = rate quote`, from `valid_from` until the next rate of the same pair.
 *
 * @property string $ulid
 */
class ExchangeRate extends Model
{
    use Auditable;
    use BelongsToCompany;
    use HasPublicUlid;

    protected $fillable = ['ulid', 'base_currency_code', 'quote_currency_code', 'rate', 'valid_from', 'source', 'import_source'];

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'rate' => 'decimal:8'];
    }
}
