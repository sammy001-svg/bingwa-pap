<?php

namespace App\Enums;

enum Role: string
{
    case Customer = 'customer';
    case Agent = 'agent';
    case Support = 'support';
    case Finance = 'finance';
    case Admin = 'admin';

    public function isStaff(): bool
    {
        return in_array($this, [self::Support, self::Finance, self::Admin], true);
    }

    /** Anyone who can move money or see other people's data signs in with a code. */
    public function needsLoginCode(): bool
    {
        return $this !== self::Customer;
    }

    public function homeRoute(): string
    {
        return match (true) {
            $this->isStaff() => 'admin.dashboard',
            $this === self::Agent => 'agent.dashboard',
            default => 'account',
        };
    }
}
