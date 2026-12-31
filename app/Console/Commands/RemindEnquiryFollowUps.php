<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Enquiry;
use App\Models\User;
use App\Services\Enquiries\EnquiryDesk;
use App\Services\Notifications\Notifier;
use App\Support\Access\Roles;
use App\Support\Billing\Features;
use App\Support\Notifications\NotificationMessage;
use App\Support\Tenancy\OrgTime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Once a day from 09:00 organisation time: one message per person about
 * enquiries to follow up today or already overdue. When that person is on
 * leave, off or has left, their manager is told instead, to transfer them.
 */
class RemindEnquiryFollowUps extends Command
{
    public const HOUR = 9;

    protected $signature = 'enquiries:remind';

    protected $description = 'Remind staff about enquiry follow-ups that are due or overdue';

    public function handle(TenantContext $context, Notifier $notifier): int
    {
        $sent = 0;
        $failed = 0;
        foreach ($context->withoutScoping(fn () => Company::where('status', Company::STATUS_ACTIVE)->get()) as $company) {
            $now = CarbonImmutable::now(OrgTime::zone($company));
            if ($now->hour < self::HOUR || ! Features::has($company, 'enquiries')) {
                continue;
            }
            try {
                $sent += $context->runAs($company->id, fn () => $this->remind($now, $notifier));
            } catch (\Throwable $e) {
                report($e);
                $failed++;
                $this->error("{$company->name}: failed -- {$e->getMessage()}");
            }
        }
        $this->info("Enquiry reminders sent: {$sent}");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function remind(CarbonImmutable $now, Notifier $notifier): int
    {
        $today = $now->toDateString();
        $due = Enquiry::open()->whereNotNull('assigned_to')->whereDate('next_follow_up_on', '<=', $today)
            ->where(fn ($q) => $q->whereNull('reminded_on')->orWhereDate('reminded_on', '<', $today))
            // Added today: whoever added it has just seen it.
            ->where('created_at', '<', $now->startOfDay()->setTimezone(config('app.timezone')))
            ->get(['id', 'assigned_to', 'next_follow_up_on'])->groupBy('assigned_to');
        if ($due->isEmpty()) {
            return 0;
        }

        $owners = Employee::whereIn('id', $due->keys())->get(EnquiryDesk::STAFF_COLUMNS);
        $statuses = app(EnquiryDesk::class)->statuses($owners); // resolved per company: it remembers today's statuses

        foreach ($owners as $owner) {
            $mine = $due[$owner->id];
            // Marked first: a second run must never send it twice.
            Enquiry::whereIn('id', $mine->pluck('id'))->toBase()->update(['reminded_on' => $today]);
            $overdue = $mine->filter(fn ($e) => $e->next_follow_up_on->toDateString() < $today)->count();
            $summary = collect([$mine->count() - $overdue ? ($mine->count() - $overdue) . ' due today' : null, $overdue ? "{$overdue} overdue" : null])->filter()->join(', ');

            if (in_array($statuses[$owner->id], ['on_leave', 'off', 'inactive'], true)) {
                foreach ($this->managersOf($owner) as $manager) {
                    $notifier->send($manager, new NotificationMessage('enquiry.reminder', "{$owner->full_name} is away with follow-ups waiting",
                        "{$summary}. Transfer them to someone who is in.", '/enquiries', [$manager->name, "{$owner->full_name}: {$summary}"]));
                }
            } else {
                $notifier->sendToEmployee($owner, new NotificationMessage('enquiry.reminder', 'Enquiry follow-ups', ucfirst($summary) . '.', '/enquiries?status=due', [$owner->full_name, $summary]));
            }
        }

        return $owners->count();
    }

    /** The reporting manager when they can transfer enquiries, else the branch's admins, else the owners. @return Collection<int, User> */
    private function managersOf(Employee $owner): Collection
    {
        $users = User::where('is_active', true)->get();
        $manager = $owner->reporting_manager_id ? $users->first(fn (User $u) => $u->employee_id === $owner->reporting_manager_id) : null;
        if ($manager?->can('enquiries.manage')) {
            return collect([$manager]);
        }

        return $users->filter(fn (User $u) => $u->hasRole(Roles::BRANCH_ADMIN) && $u->canAccessBranch($owner->branch_id))
            ->whenEmpty(fn () => $users->filter(fn (User $u) => $u->isTenantAdmin()));
    }
}
