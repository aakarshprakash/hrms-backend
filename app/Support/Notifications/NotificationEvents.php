<?php

namespace App\Support\Notifications;

/**
 * Everything the product notifies people about, and the order of the
 * variables each event passes to SMS (DLT) and WhatsApp templates -- a
 * tenant registers templates with exactly these variables, in this order.
 *
 * In-app notifications are on by default; email, SMS and WhatsApp are
 * switched on per event by the tenant.
 */
final class NotificationEvents
{
    public const CHANNELS = ['in_app', 'email', 'sms', 'whatsapp'];

    public const EXTERNAL = ['email', 'sms', 'whatsapp'];

    public const ALL = [
        'leave.submitted' => [
            'group' => 'Leave', 'label' => 'Leave request waiting for approval', 'to' => 'Approver',
            'variables' => ['Approver name', 'Employee name', 'Leave type', 'Dates'],
        ],
        'leave.decided' => [
            'group' => 'Leave', 'label' => 'Leave approved or rejected', 'to' => 'Employee',
            'variables' => ['Employee name', 'Leave type', 'Dates', 'Decision'],
        ],
        'leave.cancelled' => [
            'group' => 'Leave', 'label' => 'Leave cancelled by HR or an approver', 'to' => 'Employee',
            'variables' => ['Employee name', 'Leave type', 'Dates'],
        ],
        'regularization.submitted' => [
            'group' => 'Attendance', 'label' => 'Attendance correction waiting for approval', 'to' => 'Approver',
            'variables' => ['Approver name', 'Employee name', 'Date'],
        ],
        'regularization.decided' => [
            'group' => 'Attendance', 'label' => 'Attendance correction approved or rejected', 'to' => 'Employee',
            'variables' => ['Employee name', 'Date', 'Decision'],
        ],
        'overtime.submitted' => [
            'group' => 'Attendance', 'label' => 'Overtime claim waiting for approval', 'to' => 'Approver',
            'variables' => ['Approver name', 'Employee name', 'Date', 'Hours'],
        ],
        'overtime.decided' => [
            'group' => 'Attendance', 'label' => 'Overtime claim approved or rejected', 'to' => 'Employee',
            'variables' => ['Employee name', 'Date', 'Hours', 'Decision'],
        ],
        'attendance.daily_summary' => [
            'group' => 'Attendance', 'label' => 'Daily attendance summary: who came, who is late or absent, short teams', 'to' => 'Owners & branch admins',
            'variables' => ['Name', 'Date', 'Summary'],
        ],
        'attendance.coverage_short' => [
            'group' => 'Attendance', 'label' => 'A team is below its minimum staffing', 'to' => 'HR / attendance managers',
            'variables' => ['Team', 'Present', 'Minimum'],
        ],
        'shift_swap.requested' => [
            'group' => 'Attendance', 'label' => 'Shift swap to accept or approve', 'to' => 'Colleague / approver',
            'variables' => [],
        ],
        'shift_swap.decided' => [
            'group' => 'Attendance', 'label' => 'Shift swap accepted, approved or declined', 'to' => 'Employee',
            'variables' => [],
        ],
        'payslip.published' => [
            'group' => 'Payroll', 'label' => 'Payslip published (with a link to download the PDF)', 'to' => 'Employee',
            'variables' => ['Employee name', 'Month', 'Net pay', 'Download link'],
        ],
        'advance.submitted' => [
            'group' => 'Payroll', 'label' => 'Salary advance request waiting for approval', 'to' => 'Approver',
            'variables' => ['Approver name', 'Employee name', 'Amount'],
        ],
        'advance.decided' => [
            'group' => 'Payroll', 'label' => 'Salary advance approved or rejected', 'to' => 'Employee',
            'variables' => ['Employee name', 'Amount', 'Decision'],
        ],
        'incentive.submitted' => [
            'group' => 'Payroll', 'label' => 'Incentive waiting for approval', 'to' => 'Approver',
            'variables' => ['Approver name', 'Employee name', 'Amount', 'Month'],
        ],
        'incentive.batch_submitted' => [
            'group' => 'Payroll', 'label' => 'A batch of incentive lines waiting for approval', 'to' => 'Approver',
            'variables' => ['Approver name', 'Lines', 'Month', 'Component', 'Total'],
        ],
        'incentive.decided' => [
            'group' => 'Payroll', 'label' => 'Incentive approved', 'to' => 'Employee',
            'variables' => ['Employee name', 'Amount', 'Month'],
        ],
        'exit.submitted' => [
            'group' => 'Payroll', 'label' => 'F&F settlement waiting for approval', 'to' => 'Approver',
            'variables' => ['Approver name', 'Employee name', 'Net settlement'],
        ],
        'exit.decided' => [
            'group' => 'Payroll', 'label' => 'F&F settlement approved or sent back', 'to' => 'Whoever prepared it',
            'variables' => ['Employee name', 'Net settlement', 'Decision'],
        ],
        'enquiry.assigned' => [
            'group' => 'Enquiries', 'label' => 'Enquiry assigned or transferred', 'to' => 'Employee',
            'variables' => ['Employee name', 'Enquiries', 'Customers'],
        ],
        'enquiry.reminder' => [
            'group' => 'Enquiries', 'label' => 'Enquiry follow-ups due today or overdue', 'to' => 'Employee, or their manager when they are away',
            'variables' => ['Name', 'Summary'],
        ],
        'announcement.published' => [
            'group' => 'Announcements', 'label' => 'New announcement published', 'to' => 'Everyone it is addressed to',
            'variables' => ['Announcement title'],
        ],
    ];

    public static function exists(string $event): bool
    {
        return array_key_exists($event, self::ALL);
    }

    /** @return list<array<string, mixed>> */
    public static function catalog(): array
    {
        return collect(self::ALL)->map(fn ($e, $key) => $e + ['key' => $key])->values()->all();
    }
}
