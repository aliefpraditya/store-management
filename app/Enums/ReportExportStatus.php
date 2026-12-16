<?php

namespace App\Enums;

enum ReportExportStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu',
            self::Running => 'Diproses',
            self::Completed => 'Siap diunduh',
            self::Failed => 'Gagal',
        };
    }

    /** Still being made, so its progress changes and the file is not there yet. */
    public function isActive(): bool
    {
        return $this === self::Pending || $this === self::Running;
    }
}
