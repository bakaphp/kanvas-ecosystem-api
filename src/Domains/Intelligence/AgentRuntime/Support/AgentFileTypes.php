<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Support;

/**
 * What an agent may hand over from a machine, whether a job left it for collection or a tool pulled it.
 */
class AgentFileTypes
{
    public const int MAX_BYTES = 50 * 1024 * 1024;

    /** @var array<string, string> extension => mime type */
    public const array MIME_TYPES = [
        'csv' => 'text/csv',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xls' => 'application/vnd.ms-excel',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'json' => 'application/json',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'md' => 'text/markdown',
        'srt' => 'application/x-subrip',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'mp4' => 'video/mp4',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'wav' => 'audio/wav',
        'zip' => 'application/zip',
    ];
}
