<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Metadata for one uploaded file attached to a message.
 * The bytes live on the configured storage disk (local in dev, S3 in prod).
 */
#[Fillable(['message_id', 'file_path', 'original_name', 'mime_type', 'size'])]
class MessageAttachment extends Model
{
    use HasFactory;

    protected $table = 'message_attachments';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'message_id');
    }

    /** Public browser URL (requires `php artisan storage:link` in dev). */
    public function url(): string
    {
        return Storage::disk(config('filesystems.default'))->url($this->file_path);
    }
}