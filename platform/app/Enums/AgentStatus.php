<?php

namespace App\Enums;

enum AgentStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Suspended = 'suspended';

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::Pending => [self::Approved, self::Rejected],
            self::Approved => [self::Suspended],
            self::Rejected, self::Suspended => [self::Approved],
        };
    }

    public function actionLabel(): string
    {
        return match ($this) {
            self::Approved => 'Approve',
            self::Rejected => 'Reject',
            self::Suspended => 'Suspend',
            self::Pending => 'Return to review',
        };
    }
}
