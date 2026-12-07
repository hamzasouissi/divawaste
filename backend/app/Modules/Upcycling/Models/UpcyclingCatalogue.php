<?php

namespace App\Modules\Upcycling\Models;

use App\Modules\Audit\Models\Concerns\Auditable;
use App\Modules\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The company's catalogue of upcycled products: its public link (a secret token), whether that link answers, and what
 * the page says above the products.
 *
 * @property int $id
 * @property int $company_id
 * @property string $token
 * @property bool $is_public
 */
class UpcyclingCatalogue extends Model
{
    use Auditable;
    use BelongsToCompany;

    protected $fillable = ['token', 'is_public', 'title', 'intro', 'contact_email', 'contact_phone'];

    protected $hidden = ['token'];

    /** @var list<string> The secret of the link stays out of the audit trail. */
    protected array $auditExclude = ['token'];

    protected function casts(): array
    {
        return ['is_public' => 'boolean'];
    }

    /** The current company's catalogue, made (private) the first time it is asked for. */
    public static function current(): self
    {
        return self::query()->firstOrCreate([], ['token' => self::newToken(), 'is_public' => false]);
    }

    public static function newToken(): string
    {
        return Str::lower(Str::random(40));
    }
}
