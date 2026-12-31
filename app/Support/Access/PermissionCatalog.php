<?php

namespace App\Support\Access;

/**
 * Every permission a role can hold, grouped by module, plus the defaults for
 * the built-in roles. Tenant admins hold everything implicitly (Gate::before);
 * platform abilities ("platform.*") are never part of this catalog.
 */
final class PermissionCatalog
{
    public const CATALOG = [
        'Employees' => [
            'employees.view' => 'View the employee directory and profiles',
            'employees.manage' => 'Create, edit and terminate employees',
            'employees.sensitive' => 'View and edit bank, PAN, Aadhaar and other sensitive details',
            'exits.manage' => 'Initiate exits and prepare full & final settlements',
            'exits.approve' => 'Approve full & final settlements (pays them through payroll)',
        ],
        'Organisation' => [
            'departments.manage' => 'Manage departments and designations',
        ],
        'Attendance' => [
            'attendance.view' => 'View team attendance records',
            'attendance.manage' => 'Mark, correct and reprocess attendance',
        ],
        'Shifts' => [
            'shifts.manage' => 'Manage shifts, rosters and holidays',
        ],
        'Leave' => [
            'leaves.view' => 'View team leave requests',
            'leaves.approve' => 'Approve or reject leave, overtime and regularization requests',
            'leaves.manage' => 'Configure leave types, policies and balances',
        ],
        'Payroll' => [
            'payroll.view' => 'View payroll runs, salary structures and payslips',
            'payroll.manage' => 'Run payroll and manage salary structures',
            'payroll.finalize' => 'Lock payroll runs and publish payslips',
            'payroll.export' => 'Export the bank salary file (shows account numbers)',
        ],
        'Reports' => [
            'reports.view' => 'View statutory, compliance and HR reports',
        ],
        'Certificates' => [
            'certificates.manage' => 'Manage certificate templates and requests',
        ],
        'Employee care' => [
            'helpdesk.manage' => 'Handle helpdesk tickets and grievances',
            'announcements.manage' => 'Publish announcements and see who has read them',
        ],
        'Enquiries' => [
            'enquiries.manage' => 'See and transfer the enquiries of everyone they manage',
        ],
        'Administration' => [
            'users.manage' => 'Manage user accounts',
            'roles.manage' => 'Create and edit roles and permissions',
            'settings.manage' => 'Manage branches, company and integration settings',
            'notifications.manage' => 'Configure SMS / WhatsApp notifications',
            'insights.view' => 'View AI insights and analytics',
            'audit.view' => 'View the audit log',
            'billing.manage' => 'Manage subscription and billing',
            'dashboard.owner' => 'View the owner dashboard (every business and branch compared)',
        ],
    ];

    public const ROLE_DEFAULTS = [
        Roles::BRANCH_ADMIN => [
            'employees.view', 'employees.manage', 'employees.sensitive', 'departments.manage',
            'attendance.view', 'attendance.manage', 'shifts.manage',
            'leaves.view', 'leaves.approve', 'leaves.manage',
            'payroll.view', 'payroll.manage', 'payroll.finalize', 'payroll.export', 'reports.view',
            'exits.manage', 'exits.approve',
            'certificates.manage', 'users.manage', 'settings.manage', 'notifications.manage', 'insights.view',
            'helpdesk.manage', 'announcements.manage', 'enquiries.manage',
        ],
        Roles::HR => [
            'employees.view', 'employees.manage', 'employees.sensitive', 'departments.manage',
            'attendance.view', 'attendance.manage', 'shifts.manage',
            'leaves.view', 'leaves.approve', 'leaves.manage',
            'payroll.view', 'payroll.manage', 'payroll.export', 'reports.view', 'certificates.manage', 'insights.view',
            'exits.manage',
            'helpdesk.manage', 'announcements.manage',
        ],
        Roles::MANAGER => [
            'employees.view', 'attendance.view', 'attendance.manage', 'leaves.view', 'leaves.approve', 'insights.view',
            'enquiries.manage',
        ],
        Roles::EMPLOYEE => [],
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::CATALOG)));
    }
}
