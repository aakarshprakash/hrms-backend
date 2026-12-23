<?php

namespace App\Console\Commands;

use App\Models\AttendanceDigest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\Attendance\CoverageService;
use App\Services\Attendance\TeamDayService;
use App\Services\Notifications\Notifier;
use App\Support\Access\Roles;
use App\Support\Notifications\NotificationMessage;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * The owner's morning message: once a day, at the time the organisation
 * chose (default 10:30, its timezone), owners and branch admins get who came,
 * who is late, who is absent or on leave, per branch, and which teams are
 * below their minimum -- in the app, as a push, and by WhatsApp / SMS / email
 * when the organisation has switched those on for this event.
 */
class SendDailySummary extends Command
{
    public const DEFAULT_TIME = '10:30';

    protected $signature = 'attendance:daily-summary {--company= : Only this organisation} {--force : Send now, even before the time or if already sent}';

    protected $description = 'Send owners and branch admins the daily attendance summary';

    public function handle(TenantContext $context, TeamDayService $teamDay, CoverageService $coverage, Notifier $notifier): int
    {
        $companies = $context->withoutScoping(fn () => Company::where('status', Company::STATUS_ACTIVE)
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))->get());
        $sent = 0;
        $failed = 0;

        foreach ($companies as $company) {
            try {
                $settings = (array) $company->setting('daily_summary', []);
                if (($settings['enabled'] ?? true) === false && ! $this->option('force')) {
                    continue;
                }
                $tz = \App\Support\Tenancy\OrgTime::zone($company);
                $now = CarbonImmutable::now($tz);
                if (! $this->option('force') && $now->format('H:i') < ($settings['time'] ?? self::DEFAULT_TIME)) {
                    continue;
                }

                $sent += (int) $context->runAs($company->id, function () use ($company, $now, $teamDay, $coverage, $notifier) {
                    $date = $now->toDateString();
                    if ($this->option('force')) {
                        AttendanceDigest::whereDate('date', $date)->delete();
                    }
                    // Claim the day first: a second scheduler run (or server) can't send it twice.
                    try {
                        $digest = AttendanceDigest::create(['date' => $date]);
                    } catch (UniqueConstraintViolationException) {
                        return 0;
                    }

                    $branches = $this->branchDays($teamDay, $date);
                    if ($branches->isEmpty()) {
                        return 0; // a day off everywhere: nothing worth a message
                    }
                    $short = collect($coverage->today(null, $now)['teams'] ?? [])
                        ->filter(fn ($t) => $t['min_present'] !== null && $t['status'] === 'short' && ! $t['off_day']);

                    $recipients = User::where('is_active', true)->get()
                        ->filter(fn (User $u) => $u->isTenantAdmin() || $u->hasRole(Roles::BRANCH_ADMIN));
                    $count = 0;
                    foreach ($recipients as $user) {
                        $allowed = $user->accessibleBranchIds();
                        $mine = $allowed === null ? $branches : $branches->whereIn('branch_id', $allowed);
                        if ($mine->isEmpty()) {
                            continue;
                        }
                        $notifier->send($user, $this->message($company, $user, $now, $mine, $short));
                        $count++;
                    }
                    $digest->update(['recipients' => $count, 'sent_at' => now()]);

                    return $count;
                });
            } catch (\Throwable $e) {
                // The day stays claimed (no duplicate summaries); the failure is reported and the others still go out.
                report($e);
                $failed++;
                $this->error("{$company->name}: failed -- {$e->getMessage()}");
            }
        }

        $this->info("Daily summaries sent: {$sent}");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Each branch's day (branches where nobody is scheduled are left out). */
    private function branchDays(TeamDayService $teamDay, string $date): Collection
    {
        $employees = Employee::withoutGlobalScope(BranchScope::class)->where('status', 'active')
            ->orderBy('first_name')
            ->get(['id', 'branch_id', 'department_id', 'designation_id', 'employee_code', 'first_name', 'last_name', 'weekly_off_days', 'phone']);
        $names = Branch::withoutGlobalScope(BranchScope::class)->pluck('name', 'id');

        return $employees->groupBy('branch_id')->map(function (Collection $staff, $branchId) use ($teamDay, $date, $names) {
            $day = $teamDay->build($staff, $date, false);
            $people = collect($day['people']);

            return [
                'branch_id' => (int) $branchId,
                'name' => $names[$branchId] ?? 'Branch',
                'counts' => $day['counts'],
                'not_in' => $people->where('status', 'not_in')->pluck('name')->values(),
                'late' => $people->where('status', 'late')->pluck('name')->values(),
                'on_leave' => $people->where('status', 'on_leave')->pluck('name')->values(),
            ];
        })->filter(fn ($b) => $b['counts']['scheduled'] > 0)->sortBy('name')->values();
    }

    private function message(Company $company, User $user, CarbonImmutable $now, Collection $branches, Collection $short): NotificationMessage
    {
        $present = $branches->sum('counts.present');
        $scheduled = $branches->sum('counts.scheduled');
        $names = fn (Collection $list) => $list->take(4)->implode(', ') . ($list->count() > 4 ? ' +' . ($list->count() - 4) : '');

        $parts = $branches->map(function ($b) use ($names, $branches) {
            $c = $b['counts'];
            $line = ($branches->count() > 1 ? "{$b['name']}: " : '') . "{$c['present']}/{$c['scheduled']} in";
            $bits = array_filter([
                $c['late'] ? "{$c['late']} late" : null,
                $b['not_in']->isNotEmpty() ? 'not in: ' . $names($b['not_in']) : null,
                $b['on_leave']->isNotEmpty() ? 'on leave: ' . $names($b['on_leave']) : null,
            ]);

            return $line . ($bits ? ' (' . implode('; ', $bits) . ')' : '');
        });
        $shortLine = $short->isNotEmpty()
            ? 'Short-staffed: ' . $short->map(fn ($t) => "{$t['name']} {$t['present']}/{$t['min_present']}")->implode(', ')
            : null;
        $summary = $parts->implode('. ') . '.' . ($shortLine ? " {$shortLine}." : '');
        $first = strtok($user->name, ' ') ?: $user->name;

        return new NotificationMessage(
            event: 'attendance.daily_summary',
            title: "Today: {$present} of {$scheduled} in" . ($short->isNotEmpty() ? " · {$short->count()} team(s) short" : ''),
            body: $summary,
            link: '/attendance/manage',
            params: [$first, $now->format('D j M'), $summary],
            lines: array_values(array_filter([...$parts->all(), $shortLine])),
            actionLabel: 'Open team attendance',
            companyName: $company->name,
        );
    }
}
