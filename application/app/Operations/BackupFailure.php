<?php

declare(strict_types=1);

namespace App\Operations;

use RuntimeException;

// A short code only: never a path, key, row or customer detail.
final class BackupFailure extends RuntimeException
{
    public const MESSAGES = [
        'overlap' => 'Another backup holds the lease.',
        'lease' => 'The backup lease was lost before publication.',
        'clock' => 'The database clock is earlier than the last backup.',
        'disk' => 'The destination is unavailable or below its free-space floor.',
        'schema' => 'The schema contains an object the backup does not cover.',
        'media' => 'A media object is missing or failed its integrity check.',
        'missing' => 'A backup file is missing.',
        'signature' => 'The manifest signature is invalid.',
        'key' => 'The backup key does not open this backup.',
        'corrupt' => 'A backup file is corrupt.',
        'truncated' => 'A backup file is truncated.',
        'target' => 'The restore target must be a separate, empty database and media folder.',
        'config' => 'Backup keys or destination are not configured.',
        'grants' => 'The database user cannot read every trigger. Grant TRIGGER on the schema directly.',
        'copy' => 'The backup could not be copied to the private bucket.',
        'copy-config' => 'The private bucket for backup copies is not configured correctly.',
        'copy-size' => 'A backup file is unreadable or above the 5 GiB limit of one R2 upload.',
        'epoch' => 'The guest epoch must be above every epoch in the backup and the one this host runs.',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'Backup failed.');
    }
}
