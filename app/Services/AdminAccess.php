<?php

namespace App\Services;

class AdminAccess
{
    public const ROLES = ['super_admin', 'support', 'reviewer'];

    public const PERMISSIONS = [
        'admin.dashboard.view', 'admin.companies.view', 'admin.verifications.review',
        'admin.billing.manage', 'admin.reports.review', 'admin.employees.manage',
        'admin.plans.manage', 'admin.categories.manage', 'admin.applicants.export',
    ];

    /** @return list<string> */
    public static function permissions(?string $role): array
    {
        return match ($role) {
            null, 'super_admin' => self::PERMISSIONS,
            'support' => ['admin.dashboard.view', 'admin.companies.view', 'admin.billing.manage', 'admin.reports.review'],
            'reviewer' => ['admin.dashboard.view', 'admin.companies.view', 'admin.verifications.review', 'admin.reports.review'],
            default => [],
        };
    }
}
