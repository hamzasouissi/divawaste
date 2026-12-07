<?php

namespace App\Modules\Upcycling\Models;

use App\Modules\Audit\Models\Concerns\Auditable;
use App\Modules\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * The sheet of an upcycled article in the catalogue: what buyers read of it, its price, and whether it is shown.
 *
 * @property int $id
 * @property int $article_id
 * @property bool $is_published
 */
class CatalogueProduct extends Model
{
    use Auditable;
    use BelongsToCompany;

    protected $fillable = ['article_id', 'is_published', 'title', 'description', 'price', 'currency_code', 'min_quantity', 'lead_time_days'];

    protected function casts(): array
    {
        return ['is_published' => 'boolean', 'min_quantity' => 'integer', 'lead_time_days' => 'integer'];
    }
}
