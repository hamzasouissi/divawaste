<?php

namespace App\Modules\Upcycling\Models;

use App\Modules\Audit\Models\Concerns\Auditable;
use App\Modules\Common\Models\Concerns\HasPublicUlid;
use App\Modules\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * What a buyer asked from the public catalogue, until it becomes a client order or is declined.
 *
 * @property string $ulid
 * @property string $status
 * @property int|null $article_id
 */
class CatalogueRequest extends Model
{
    use Auditable;
    use BelongsToCompany;
    use HasPublicUlid;

    protected $fillable = ['ulid', 'article_id', 'buyer_name', 'buyer_company', 'email', 'phone', 'country_code', 'quantity', 'message', 'status',
        'customer_order_id', 'notes', 'handled_by_user_id', 'handled_at', 'locale'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'handled_at' => 'datetime'];
    }
}
