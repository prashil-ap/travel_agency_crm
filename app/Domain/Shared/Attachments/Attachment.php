<?php

namespace App\Domain\Shared\Attachments;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\URL;

/** Private document stored under tenants/{id}/... Never publicly accessible. */
class Attachment extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = ['attachable_type', 'attachable_id', 'category', 'disk', 'path', 'original_name', 'mime_type', 'size', 'uploaded_by'];

    protected $hidden = ['path', 'disk'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Short-lived signed link; the download route additionally checks login, membership and policy. */
    public function downloadUrl(int $minutes = 5): string
    {
        return URL::temporarySignedRoute('attachments.download', now()->addMinutes($minutes), ['attachment' => $this->id]);
    }
}
