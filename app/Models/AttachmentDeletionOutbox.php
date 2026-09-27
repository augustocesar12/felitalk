<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttachmentDeletionOutbox extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DELETED = 'deleted';

    public const TYPE_ATTACHMENT = 'attachment';

    public const TYPE_ORGANIZATION_PREFIX = 'organization_prefix';

    protected $table = 'attachment_deletion_outbox';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
