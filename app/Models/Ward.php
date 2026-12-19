<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Database\Factories\WardFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A ward of one branch (General Ward, ICU...). Beds belong to a ward.
 *
 * @property int $id
 * @property int $branch_id
 * @property string $name
 * @property bool $is_active
 */
class Ward extends Model
{
    /** @use HasFactory<WardFactory> */
    use BelongsToBranch, HasFactory;

    protected $fillable = ['branch_id', 'name', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return HasMany<Bed, $this> */
    public function beds(): HasMany
    {
        return $this->hasMany(Bed::class);
    }
}
