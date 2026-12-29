<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Models;

use Illuminate\Support\Carbon;
use Kanvas\HumanResources\Meetings\Models\BaseModel;

/**
 * @property int $id
 * @property int $meeting_recording_uploads_id
 * @property int $part_index
 * @property int $size_bytes
 * @property string $sha256
 * @property Carbon $created_at
 */
class MeetingRecordingUploadPart extends BaseModel
{
    public const null UPDATED_AT = null;

    protected $table = 'meeting_recording_upload_parts';

    protected function casts(): array
    {
        return [
            'part_index' => 'integer',
            'size_bytes' => 'integer',
        ];
    }
}
