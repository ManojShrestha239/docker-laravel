<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Online/offline state + last seen per identity.
 */
#[Fillable(['identity_id', 'is_online', 'last_seen_at'])]
class Presence extends Model
{
    use HasFactory;

    protected $table = 'presence';

    public $incrementing = false;

    protected $primaryKey = 'identity_id';

    protected $keyType = 'int';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_online' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }

    public function identity(): BelongsTo
    {
        return $this->belongsTo(ChatIdentity::class, 'identity_id');
    }
}