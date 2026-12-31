<?php

namespace App\Services\Enquiries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Matches a file's own headings to enquiry fields: our template, everyday spreadsheets,
 * and the lead exports from Instagram and Facebook (Meta).
 */
class EnquiryColumns
{
    /** Meta's platform codes and the lead source each becomes. */
    public const PLATFORMS = ['ig' => 'Instagram', 'fb' => 'Facebook'];

    /** Headings with everything but letters and digits removed. */
    private const NAMES = [
        'name' => ['name', 'fullname', 'customername', 'customer', 'leadname', 'clientname'],
        'first_name' => ['firstname'],
        'last_name' => ['lastname'],
        'phone' => ['phone', 'phonenumber', 'phoneno', 'mobile', 'mobilenumber', 'mobileno', 'contactnumber', 'contactno', 'whatsapp', 'whatsappnumber'],
        'title' => ['title', 'interestedin', 'product', 'model', 'carmodel'],
        'requirement' => ['requirement', 'requirements', 'message', 'notes', 'comments', 'remarks'],
        'source' => ['source', 'leadsource'],
        'platform' => ['platform'],
        'campaign' => ['campaign', 'campaignname'],
        'handled_by' => ['handledby', 'employeecode', 'staffcode', 'assignedto'],
        'form' => ['formname'],
        'sent' => ['createdtime'],
    ];

    /** Meta's own bookkeeping, of no use to a salesperson. */
    private const META = ['adid', 'adname', 'adsetid', 'adsetname', 'campaignid', 'formid', 'isorganic', 'leadstatus', 'inboxurl', 'retaileritemid'];

    /** The rest of our own Excel export, which is no use as a note. */
    private const EXPORT = ['nextfollowup', 'with', 'coveringfor', 'lostreason', 'added', 'closed'];

    /** @var array<int, string> column number => field */
    private array $fields = [];

    /** @var array<int, string> column number => heading of anything else, such as the form's own questions */
    private array $extra = [];

    /** @param list<string> $header */
    public function __construct(array $header)
    {
        $keys = array_map(fn ($h) => preg_replace('/[^\p{L}\p{N}]+/u', '', Str::lower($h)), $header);
        $isMeta = in_array('createdtime', $keys, true) && array_intersect(['formid', 'adid', 'campaignid'], $keys);

        $isExport = ! array_diff(self::EXPORT, $keys);

        foreach ($keys as $i => $key) {
            $field = collect(self::NAMES)->search(fn ($names) => in_array($key, $names, true));
            if ($field !== false) {
                $this->fields[$i] = $field;
            } elseif ($isMeta && $key === 'id') {
                $this->fields[$i] = 'external_id';
            } elseif ($isExport && $key === 'status') {
                $this->fields[$i] = 'status';
            } elseif ($key !== '' && ! ($isExport && in_array($key, self::EXPORT, true)) && ! ($isMeta && in_array($key, self::META, true))) {
                $this->extra[$i] = Str::ucfirst(trim(str_replace('_', ' ', $header[$i]), ' ?:'));
            }
        }

        if (! array_intersect(['name', 'first_name'], $this->fields) || ! in_array('phone', $this->fields, true)) {
            throw ValidationException::withMessages(['file' => 'The first row needs column headings, with at least a name and a phone column. Download the template to see an example.']);
        }
    }

    /**
     * @param  list<string>  $cells
     * @return array<string, string|null> only the fields this row fills in
     */
    public function read(array $cells): array
    {
        $row = [];
        foreach ($this->fields as $i => $field) {
            // Meta puts "p:" before phone numbers and "l:" before lead ids.
            $value = preg_replace('/^[pl]:(?=[+\d])/', '', $cells[$i] ?? '');
            if ($value !== '') {
                $row[$field] ??= $value;
            }
        }

        $row['name'] ??= trim(($row['first_name'] ?? '').' '.($row['last_name'] ?? '')) ?: null;
        $row['title'] ??= $row['form'] ?? null;
        $row['source'] ??= isset($row['platform']) ? self::PLATFORMS[Str::lower($row['platform'])] ?? $row['platform'] : null;

        $notes = array_filter([$row['requirement'] ?? null, isset($row['sent']) ? 'Form sent: '.$this->date($row['sent']) : null]);
        foreach ($this->extra as $i => $question) {
            if (($cells[$i] ?? '') !== '') {
                $notes[] = "{$question}: {$cells[$i]}";
            }
        }
        $row['requirement'] = $notes ? Str::limit(implode("\n", $notes), 4900) : null;

        return array_diff_key($row, array_flip(['first_name', 'last_name', 'platform', 'form', 'sent']));
    }

    private function date(string $value): string
    {
        // The time as Meta wrote it, in the ad account's own time zone.
        return rescue(fn () => CarbonImmutable::parse($value)->format('j M Y, g:i a'), $value, false);
    }
}
