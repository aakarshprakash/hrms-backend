<?php

namespace App\Services\Enquiries;

use App\Models\Employee;
use App\Models\Enquiry;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Enquiries from an Excel or CSV file, including Facebook and Instagram lead
 * exports. A bad row is reported and skipped; the rest still goes in.
 */
class EnquiryImporter
{
    public const MAX_ROWS = 2000;

    private const MAX_REPORTED_ERRORS = 50;

    /** Words in a file's source column => our source. */
    private const SOURCE_WORDS = [
        'walk_in' => ['walk', 'showroom', 'visit'],
        'referral' => ['refer'],
        'digital' => ['facebook', 'instagram', 'google', 'online', 'web', 'whatsapp', 'digital', 'portal'],
        'telecall' => ['call', 'phone', 'tele'],
    ];

    public function __construct(private readonly EnquiryDesk $desk) {}

    /**
     * @param  array{source?: ?string, campaign?: ?string, branch_id?: ?int}  $all  chosen for the whole file; they win over the file's own
     * @return array{imported: int, existing: int, skipped: int, errors: list<array{row: int, message: string}>}
     */
    public function import(UploadedFile $file, User $actor, ?Employee $me, array $all): array
    {
        $result = ['imported' => 0, 'existing' => 0, 'skipped' => 0, 'errors' => []];
        $staff = $this->desk->receivers()->get(EnquiryDesk::STAFF_COLUMNS)->keyBy(fn (Employee $e) => Str::lower($e->employee_code));
        $added = [];

        DB::transaction(function () use ($file, $actor, $me, $all, $staff, &$result, &$added) {
            $columns = null;
            $count = 0;
            foreach (EnquiryFile::rows($file) as $line => $cells) {
                if ($columns === null) {
                    $columns = new EnquiryColumns($cells);

                    continue;
                }
                if (++$count > self::MAX_ROWS) {
                    $this->fail($result, $line, 'Stopped: a file can have at most ' . self::MAX_ROWS . ' rows.');
                    break;
                }
                try {
                    // A savepoint per row, so a bad one rolls back alone.
                    $enquiry = DB::transaction(fn () => $this->row($columns->read($cells), $actor, $me, $all, $staff));
                } catch (ValidationException $e) {
                    $this->fail($result, $line, $e->validator->errors()->first());

                    continue;
                }
                if (! $enquiry) {
                    $result['existing']++;

                    continue;
                }
                $result['imported']++;
                $added[$enquiry->assigned_to][] = $enquiry;
            }
            if ($columns === null) {
                throw ValidationException::withMessages(['file' => 'This file is empty.']);
            }
        });

        foreach (Employee::withoutGlobalScope(BranchScope::class)->findMany(array_keys($added)) as $owner) {
            $this->desk->notifyOwner($owner, $actor, collect($added[$owner->id]));
        }

        return $result;
    }

    /** Null when the customer is already in: an open enquiry, or the same campaign uploaded before. */
    private function row(array $data, User $actor, ?Employee $me, array $all, $staff): ?Enquiry
    {
        if (preg_match('/^\d([.,]\d+)?E\+?\d+$/i', (string) ($data['phone'] ?? ''))) {
            throw ValidationException::withMessages(['phone' => "Excel shortened this phone number to {$data['phone']}. Format the column as Text, enter it again and upload."]);
        }
        if (in_array($data['status'] ?? null, [Enquiry::LABELS['won'], Enquiry::LABELS['lost']], true)) {
            throw ValidationException::withMessages(['status' => 'This enquiry is already closed.']);
        }
        $v = Validator::make([
            'customer_name' => $data['name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'campaign' => $all['campaign'] ?? $data['campaign'] ?? null,
            'requirement' => collect([$data['title'] ?? null, $data['requirement'] ?? null])->filter()->join("\n") ?: 'Imported enquiry',
        ], [
            'customer_name' => ['required', 'string', 'max:191'],
            'phone' => ['required', 'string', 'max:40'],
            'campaign' => ['nullable', 'string', 'max:120'],
            'requirement' => ['string', 'max:5000'],
        ])->validate();
        $v['phone'] = Phone::e164($v['phone']) ?? throw ValidationException::withMessages(['phone' => "“{$v['phone']}” is not a valid phone number."]);
        $v['source'] = $all['source'] ?? $this->source($data['source'] ?? '');

        if ($this->desk->openFor($v['phone']) || (filled($v['campaign'] ?? null)
            && Enquiry::withoutGlobalScope(BranchScope::class)->where('phone', $v['phone'])->where('campaign', $v['campaign'])->exists())) {
            return null;
        }

        if ($code = $data['handled_by'] ?? null) {
            $owner = $staff->get(Str::lower($code)) ?? throw ValidationException::withMessages(['handled_by' => "No active colleague with a login has the employee code {$code}."]);
        } else {
            $owner = $this->desk->nextInTurn($all['branch_id'] ?? null) ?? $me
                ?? throw ValidationException::withMessages(['handled_by' => 'Nobody to give this to: fill in “Handled by” or set up automatic assignment.']);
        }

        return $this->desk->add($v, $owner, $actor, "Imported from a file for {$owner->full_name}");
    }

    private function source(string $text): string
    {
        return collect(self::SOURCE_WORDS)->search(fn ($words) => Str::contains($text, $words, ignoreCase: true)) ?: 'other';
    }

    private function fail(array &$result, int $line, string $message): void
    {
        $result['skipped']++;
        if (count($result['errors']) < self::MAX_REPORTED_ERRORS) {
            $result['errors'][] = ['row' => $line, 'message' => $message];
        }
    }
}
