<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Enquiry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The optional enquiries module: the switch, who sees what, and handing over an absent person's enquiries. */
class EnquiryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Branch $branch;

    private User $admin;

    private User $asha;

    private User $ravi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeCompany('Enquiry Motors');
        $this->branch = $this->makeBranch($this->company);
        $this->admin = $this->makeUser('branch_admin', $this->branch)['user'];
        $this->asha = $this->makeUser('employee', $this->branch, true, ['first_name' => 'Asha', 'last_name' => 'Nair'])['user'];
        $this->ravi = $this->makeUser('employee', $this->branch, true, ['first_name' => 'Ravi', 'last_name' => 'Menon'])['user'];
        $this->company->update(['settings' => ['enquiries' => ['enabled' => true]]]);
    }

    private function add(User $by, array $data = []): array
    {
        return $this->actingAs($by, 'sanctum')->postJson('/api/enquiries', $data + [
            'customer_name' => 'Suresh', 'phone' => '98470 12345', 'source' => 'walk_in', 'requirement' => 'Jupiter 125, exchange', 'allow_duplicate' => true,
        ])->assertCreated()->json('data');
    }

    private function staffRow(User $viewer, User $of): array
    {
        return collect($this->actingAs($viewer, 'sanctum')->getJson('/api/enquiries/staff')->assertOk()->json('data'))->firstWhere('id', $of->employee_id);
    }

    public function test_the_module_is_off_until_switched_on_and_keeps_its_data_when_off(): void
    {
        $this->add($this->asha);

        $this->actingAs($this->asha, 'sanctum')->putJson('/api/enquiries/settings', ['enabled' => false])->assertForbidden();
        $this->actingAs($this->admin, 'sanctum')->putJson('/api/enquiries/settings', ['enabled' => false])
            ->assertOk()->assertJsonPath('data.in_plan', true)->assertJsonPath('data.enabled', false);
        $this->getJson('/api/enquiries')->assertForbidden()->assertJsonPath('code', 'MODULE_OFF');
        $this->assertNotContains('enquiries', $this->getJson('/api/auth/me')->assertOk()->json('data.features') ?? []);

        $this->putJson('/api/enquiries/settings', ['enabled' => true])->assertOk();
        $this->assertSame(1, $this->getJson('/api/enquiries')->assertOk()->json('meta.total'));

        $this->assertFalse(\App\Support\Billing\Features::has($this->makeCompany('Fresh'), 'enquiries'));
    }

    public function test_staff_see_only_their_own_and_a_manager_only_their_team(): void
    {
        $id = $this->add($this->asha)['id'];
        $manager = $this->makeUser('manager', $this->branch)['user'];

        foreach ([$this->ravi, $manager] as $outsider) {
            $this->actingAs($outsider, 'sanctum')->getJson("/api/enquiries/{$id}")->assertNotFound();
            $this->putJson("/api/enquiries/{$id}", ['status' => 'won'])->assertNotFound();
            $this->postJson('/api/enquiries/transfer', ['enquiry_id' => $id, 'to_employee_id' => $outsider->employee_id])->assertStatus(422);
            $this->assertSame(0, $this->getJson('/api/enquiries')->json('meta.total'));
        }
        $this->actingAs($this->ravi, 'sanctum')->postJson('/api/enquiries', [
            'customer_name' => 'X', 'phone' => '9847012345', 'source' => 'other', 'requirement' => 'Y', 'assigned_to' => $this->asha->employee_id,
        ])->assertForbidden();

        Employee::find($this->asha->employee_id)->update(['reporting_manager_id' => $manager->employee_id]);
        $this->actingAs($manager->fresh(), 'sanctum')->getJson("/api/enquiries/{$id}")->assertOk();
        $this->actingAs($this->admin, 'sanctum')->getJson("/api/enquiries/{$id}")->assertOk()->assertJsonPath('data.phone', '+919847012345');
    }

    public function test_an_absent_persons_open_enquiries_all_move_to_someone_who_is_in(): void
    {
        $first = $this->add($this->asha);
        $this->add($this->asha, ['customer_name' => 'Latha']);
        $won = $this->add($this->asha, ['customer_name' => 'Closed']);
        $this->putJson("/api/enquiries/{$won['id']}", ['status' => 'won'])->assertOk();
        Attendance::create(['employee_id' => $this->ravi->employee_id, 'branch_id' => $this->branch->id, 'date' => now()->toDateString(), 'status' => 'present', 'check_in' => now()]);

        $asha = $this->staffRow($this->admin, $this->asha);
        $this->assertFalse($asha['in_today']);
        $this->assertSame(2, $asha['open']);
        $this->assertTrue($this->staffRow($this->admin, $this->ravi)['in_today']);
        $this->assertSame('away', $this->staffRow($this->ravi, $this->asha)['status']); // a colleague isn't told why

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/enquiries/transfer', [
            'from_employee_id' => $this->asha->employee_id, 'to_employee_id' => $this->ravi->employee_id, 'note' => 'Asha is away',
        ])->assertOk()->assertJsonPath('data.moved', 2);

        $this->assertSame($this->asha->employee_id, Enquiry::find($won['id'])->assigned_to);
        $this->assertSame(1, $this->ravi->fresh()->notifications()->count());
        $this->actingAs($this->ravi, 'sanctum')->getJson("/api/enquiries/{$first['id']}")->assertOk()
            ->assertJsonPath('data.events.0.body', 'Transferred from Asha Nair to Ravi Menon: Asha is away');
        $this->actingAs($this->asha, 'sanctum')->getJson("/api/enquiries/{$first['id']}")->assertNotFound();
    }

    public function test_staff_hand_over_their_own_but_never_to_someone_who_cannot_open_it(): void
    {
        $id = $this->add($this->asha)['id'];
        $noLogin = $this->makeUser('employee', $this->branch)['user'];
        $noLogin->forceFill(['is_active' => false])->save();
        $elsewhere = $this->makeUser('employee', $this->makeBranch($this->makeCompany('Other Co')))['user'];

        $this->actingAs($this->asha, 'sanctum');
        foreach ([$noLogin, $elsewhere] as $bad) {
            $this->postJson('/api/enquiries/transfer', ['enquiry_id' => $id, 'to_employee_id' => $bad->employee_id])
                ->assertStatus(422)->assertJsonValidationErrors('to_employee_id');
        }
        $this->postJson('/api/enquiries/transfer', ['enquiry_id' => $id, 'to_employee_id' => $this->ravi->employee_id])->assertOk();
    }

    public function test_a_leavers_open_enquiries_stay_listed_until_moved(): void
    {
        $this->add($this->asha);
        Employee::find($this->asha->employee_id)->update(['status' => 'terminated']);
        $this->asha->forceFill(['is_active' => false])->save();

        $row = $this->staffRow($this->admin, $this->asha);
        $this->assertSame(['inactive', 1, false], [$row['status'], $row['open'], $row['can_receive']]);
    }

    public function test_losing_an_enquiry_needs_a_reason_and_reopening_clears_it(): void
    {
        $id = $this->add($this->asha)['id'];
        $this->putJson("/api/enquiries/{$id}", ['status' => 'lost'])->assertStatus(422);
        $this->putJson("/api/enquiries/{$id}", ['status' => 'lost', 'lost_reason' => 'Price'])->assertOk()->assertJsonPath('data.next_follow_up_on', null);
        $this->putJson("/api/enquiries/{$id}", ['status' => 'follow_up', 'next_follow_up_on' => '2027-01-05', 'note' => 'Called back'])
            ->assertOk()->assertJsonPath('data.lost_reason', null)->assertJsonPath('data.next_follow_up_on', '2027-01-05');
        $this->postJson('/api/enquiries', ['customer_name' => 'A', 'phone' => '123', 'source' => 'other', 'requirement' => 'B'])->assertStatus(422);
    }

    private function punchIn(User $user): void
    {
        Attendance::create(['employee_id' => $user->employee_id, 'branch_id' => $this->branch->id, 'date' => now()->toDateString(), 'status' => 'present', 'check_in' => now()]);
    }

    private function upload(string $name, string $content, array $data = [])
    {
        return $this->actingAs($this->admin, 'sanctum')->post('/api/enquiries/import', $data + ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent($name, $content)], ['Accept' => 'application/json']);
    }

    public function test_a_number_with_an_open_enquiry_is_refused_until_confirmed(): void
    {
        $this->add($this->asha);
        $again = ['customer_name' => 'Suresh K', 'phone' => '+91 9847012345', 'source' => 'telecall', 'requirement' => 'Price'];

        $this->actingAs($this->ravi, 'sanctum')->postJson('/api/enquiries', $again)->assertStatus(409)
            ->assertJsonPath('code', 'DUPLICATE_ENQUIRY')->assertJsonPath('message', 'This number already has an open enquiry with Asha Nair, added ' . now()->format('j M Y') . '.');
        $this->postJson('/api/enquiries', $again + ['allow_duplicate' => true])->assertCreated();

        Enquiry::query()->update(['status' => 'won']); // a past customer coming back is not a duplicate
        $this->postJson('/api/enquiries', $again)->assertCreated();
    }

    public function test_cover_is_given_back_to_whoever_it_belongs_to(): void
    {
        $covered = $this->add($this->asha)['id'];
        $forGood = $this->add($this->asha)['id'];
        $meera = $this->makeUser('employee', $this->branch)['user'];
        $this->actingAs($this->admin, 'sanctum');
        $move = fn (int $id, User $to, bool $cover) => $this->postJson('/api/enquiries/transfer', ['enquiry_id' => $id, 'to_employee_id' => $to->employee_id, 'cover' => $cover])->assertOk();
        $move($forGood, $this->ravi, false);
        $move($covered, $this->ravi, true);
        $move($covered, $meera, true); // the cover goes on leave too: it is still Asha's

        $this->assertSame(1, $this->staffRow($this->admin, $this->asha)['covered']);
        $this->postJson('/api/enquiries/give-back', ['employee_id' => $this->asha->employee_id])->assertOk()->assertJsonPath('data.moved', 1);

        $this->assertSame([$this->asha->employee_id, null], [Enquiry::find($covered)->assigned_to, Enquiry::find($covered)->covering_for]);
        $this->assertSame($this->ravi->employee_id, Enquiry::find($forGood)->assigned_to);
        $this->postJson('/api/enquiries/give-back', ['employee_id' => $this->asha->employee_id])->assertStatus(422);
    }

    public function test_automatic_assignment_takes_turns_and_skips_people_who_are_away(): void
    {
        $meera = $this->makeUser('employee', $this->branch)['user'];
        $this->actingAs($this->admin, 'sanctum');
        $auto = fn () => $this->postJson('/api/enquiries', ['customer_name' => 'C', 'phone' => '9847012345', 'source' => 'digital', 'requirement' => 'R', 'auto' => true, 'allow_duplicate' => true]);
        $auto()->assertStatus(422); // nobody picked

        $this->putJson('/api/enquiries/settings', ['round_robin_ids' => [$this->asha->employee_id, $this->ravi->employee_id, $meera->employee_id]])->assertOk();
        $this->punchIn($this->asha);
        $this->punchIn($meera);
        $owners = collect(range(1, 4))->map(fn () => $auto()->assertCreated()->json('data.assignee.id'))->all();
        $this->assertSame([$this->asha->employee_id, $meera->employee_id, $this->asha->employee_id, $meera->employee_id], $owners);
        $this->assertTrue($this->company->fresh()->setting('enquiries.enabled')); // the pointer keeps the other settings

        $this->actingAs($this->ravi, 'sanctum');
        $auto()->assertForbidden();
    }

    public function test_reminders_go_out_once_a_day_and_to_the_manager_when_the_owner_is_away(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        foreach ([[$this->asha, 0], [$this->asha, -2], [$this->asha, 3], [$this->ravi, 0]] as [$owner, $days]) {
            $id = $this->add($owner)['id'];
            Enquiry::whereKey($id)->update(['next_follow_up_on' => now()->addDays($days)->toDateString(), 'created_at' => now()->subDays(5)]);
        }
        Employee::find($this->ravi->employee_id)->update(['weekly_off_days' => range(0, 6)]);
        $sent = fn (User $u) => $u->notifications()->where('type', 'enquiry.reminder')->pluck('data');

        $this->artisan('enquiries:remind')->assertSuccessful();
        $this->assertCount(0, $sent($this->asha)); // before 09:00
        $this->travelTo(now()->startOfDay()->addHours(9));
        $this->artisan('enquiries:remind')->assertSuccessful();
        $this->artisan('enquiries:remind')->assertSuccessful();

        $this->assertSame(['1 due today, 1 overdue.'], $sent($this->asha)->pluck('body')->all());
        $this->assertCount(0, $sent($this->ravi));
        $this->assertSame(['Ravi Menon is away with follow-ups waiting'], $sent($this->admin)->pluck('title')->all());

        $this->travel(1)->days();
        $this->artisan('enquiries:remind')->assertSuccessful();
        $this->assertCount(2, $sent($this->asha));

        $this->company->update(['settings' => ['enquiries' => ['enabled' => false]]]);
        $this->travel(1)->days();
        $this->artisan('enquiries:remind')->assertSuccessful();
        $this->assertCount(2, $sent($this->asha));
    }

    public function test_deals_follow_the_enquiry_and_keep_it_open(): void
    {
        $id = $this->add($this->asha)['id'];
        $deal = $this->postJson("/api/enquiries/{$id}/deals", ['title' => 'Jupiter 125', 'value' => 95000])->assertCreated()->json('data');
        $this->assertSame('new', $deal['stage']);
        $this->putJson("/api/enquiries/{$id}", ['status' => 'won'])->assertStatus(422);
        $this->actingAs($this->ravi, 'sanctum')->putJson("/api/enquiries/deals/{$deal['id']}", ['stage' => 'won'])->assertNotFound();
        $this->assertCount(0, $this->getJson('/api/enquiries/deals')->json('data'));

        $this->actingAs($this->asha, 'sanctum')->postJson('/api/enquiries/transfer', ['enquiry_id' => $id, 'to_employee_id' => $this->ravi->employee_id])->assertOk();
        $this->actingAs($this->ravi, 'sanctum');
        $this->assertSame('Ravi Menon', $this->getJson('/api/enquiries/deals')->json('data.0.assignee'));
        $this->putJson("/api/enquiries/deals/{$deal['id']}", ['stage' => 'lost'])->assertStatus(422);
        $this->putJson("/api/enquiries/deals/{$deal['id']}", ['stage' => 'won'])->assertOk();
        $this->putJson("/api/enquiries/{$id}", ['status' => 'won'])->assertOk();
        $this->putJson("/api/enquiries/deals/{$deal['id']}", ['stage' => 'booking'])->assertStatus(422); // reopen the enquiry first
        $this->postJson("/api/enquiries/{$id}/deals", ['title' => 'Another'])->assertStatus(422);
    }

    public function test_the_report_counts_conversion_and_sales_by_staff_source_and_campaign(): void
    {
        // Asha: 4 added, 1 won (95,000), 1 lost. Ravi: 1 added, won (1,05,500).
        $ids = collect(range(1, 4))->map(fn ($i) => $this->add($this->asha, $i <= 2 ? ['campaign' => 'Onam offer'] : [])['id']);
        $ravis = $this->add($this->ravi, ['source' => 'digital'])['id'];
        foreach ([[$this->asha, $ids[0], 95000], [$this->ravi, $ravis, 105500]] as [$user, $id, $value]) {
            $deal = $this->actingAs($user, 'sanctum')->postJson("/api/enquiries/{$id}/deals", ['title' => 'D', 'value' => $value])->json('data.id');
            $this->putJson("/api/enquiries/deals/{$deal}", ['stage' => 'won'])->assertOk();
            $this->putJson("/api/enquiries/{$id}", ['status' => 'won'])->assertOk();
        }
        $this->actingAs($this->asha, 'sanctum')->putJson("/api/enquiries/{$ids[1]}", ['status' => 'lost', 'lost_reason' => 'Price'])->assertOk();
        $url = '/api/enquiries/report?from=' . now()->toDateString() . '&to=' . now()->toDateString();
        $this->getJson($url)->assertForbidden();

        $data = $this->actingAs($this->admin, 'sanctum')->getJson($url)->assertOk()->json('data');
        $row = fn ($name, $total, $open, $won, $lost, $conversion, $sales) => ['name' => $name, 'total' => $total, 'open' => $open, 'won' => $won, 'lost' => $lost, 'conversion' => $conversion, 'sales' => $sales];
        $this->assertEquals(array_diff_key($row('', 5, 2, 2, 1, 40.0, 200500), ['name' => 1]), $data['totals']);
        $this->assertEquals([$row('Asha Nair', 4, 2, 1, 1, 25.0, 95000), $row('Ravi Menon', 1, 0, 1, 0, 100.0, 105500)], $data['by_staff']);
        $this->assertEquals([$row('Walk-in', 4, 2, 1, 1, 25.0, 95000), $row('Online', 1, 0, 1, 0, 100.0, 105500)], $data['by_source']);
        $this->assertEquals([$row('No campaign', 3, 2, 1, 0, 33.3, 105500), $row('Onam offer', 2, 0, 1, 1, 50.0, 95000)], $data['by_campaign']);

        $past = now()->subDay()->toDateString();
        $this->assertSame(0, $this->getJson("/api/enquiries/report?from={$past}&to={$past}")->json('data.totals.total'));
    }

    public function test_an_excel_export_is_audited_and_can_be_imported_again(): void
    {
        $this->add($this->asha, ['campaign' => 'Onam offer']);
        $this->actingAs($this->asha, 'sanctum')->get('/api/enquiries/export')->assertForbidden();
        $bytes = $this->actingAs($this->admin, 'sanctum')->get('/api/enquiries/export?status=open')->assertOk()->getContent();
        $this->assertDatabaseHas('activity_log', ['event' => 'data_export', 'causer_id' => $this->admin->id]);

        $this->upload('enquiries.xlsx', $bytes)->assertOk()->assertJsonPath('data.existing', 1)->assertJsonPath('data.imported', 0);
        Enquiry::query()->delete();
        $this->upload('enquiries.xlsx', $bytes)->assertOk()->assertJsonPath('data.imported', 1);
        $e = Enquiry::sole();
        $e->update(['status' => 'won', 'closed_at' => now()]);
        $closed = $this->get('/api/enquiries/export')->assertOk()->getContent();
        $this->upload('enquiries.xlsx', $closed)->assertOk()->assertJsonPath('data.imported', 0)->assertJsonPath('data.errors.0.message', 'This enquiry is already closed.');
        $this->assertSame(['Suresh', '+919847012345', 'walk_in', 'Onam offer', 'Jupiter 125, exchange', $this->asha->employee_id],
            [$e->customer_name, $e->phone, $e->source, $e->campaign, $e->requirement, $e->assigned_to]);
    }

    public function test_import_skips_bad_rows_and_reports_them(): void
    {
        $code = Employee::find($this->ravi->employee_id)->employee_code;
        $csv = "Full Name,Mobile No,Lead source,Requirement,Handled by\n"
            . "Anu,9847000001,Facebook ads,Ntorq,{$code}\nBinu,9847000002,Showroom walk-in,,\n,9847000003,,,\nCini,12,,,\nDevi,9847000004,,,NOPE\nAnu,98470 00001,,,\n";

        $result = $this->upload('leads.csv', $csv, ['campaign' => 'Expo'])->assertOk()->json('data');
        $this->assertSame([2, 1, 3], [$result['imported'], $result['existing'], $result['skipped']]);
        $this->assertSame([4, 5, 6], array_column($result['errors'], 'row'));
        $anu = Enquiry::firstWhere('customer_name', 'Anu');
        $this->assertSame(['digital', 'Expo', $this->ravi->employee_id], [$anu->source, $anu->campaign, $anu->assigned_to]);
        $this->assertSame($this->admin->employee_id, Enquiry::firstWhere('customer_name', 'Binu')->assigned_to);

        $this->upload('leads.csv', "City,Colour\nKannur,Red\n")->assertStatus(422);
        $this->actingAs($this->asha, 'sanctum')->post('/api/enquiries/import', [], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_the_board_and_filters_show_only_what_matches(): void
    {
        $this->add($this->asha, ['campaign' => 'Onam offer']);
        $old = $this->add($this->ravi)['id'];
        Enquiry::whereKey($old)->update(['status' => 'won', 'closed_at' => now()->subDays(40)]);

        $this->actingAs($this->admin, 'sanctum');
        $this->assertCount(1, $this->getJson('/api/enquiries?view=board')->assertOk()->json('data'));
        $this->assertSame(1, $this->getJson('/api/enquiries?campaign=Onam%20offer')->json('meta.total'));
        $this->assertSame(['Onam offer'], $this->getJson('/api/enquiries/campaigns')->json('data'));
    }

    public function test_performance_credits_the_person_who_did_the_work(): void
    {
        $monday = \Carbon\CarbonImmutable::parse('2026-12-14 10:00', 'Asia/Kolkata');
        $this->travelTo($monday);
        $answered = $this->add($this->asha)['id'];
        $late = $this->add($this->asha)['id'];
        $moved = $this->add($this->asha)['id'];
        $this->travelTo($monday->addMinutes(30));
        $this->putJson("/api/enquiries/{$answered}", ['note' => 'Called', 'status' => 'follow_up'])->assertOk(); // two events, one customer
        $this->travelTo($monday->addDays(2));
        $this->postJson('/api/enquiries/transfer', ['enquiry_id' => $moved, 'to_employee_id' => $this->ravi->employee_id])->assertOk();
        $this->putJson("/api/enquiries/{$late}", ['status' => 'lost', 'lost_reason' => 'Price'])->assertOk();
        $deal = $this->postJson("/api/enquiries/{$answered}/deals", ['title' => 'D', 'value' => 95000])->json('data.id');
        $this->putJson("/api/enquiries/deals/{$deal}", ['stage' => 'won'])->assertOk();
        $this->putJson("/api/enquiries/{$answered}", ['status' => 'won'])->assertOk();
        $this->actingAs($this->ravi, 'sanctum')->putJson("/api/enquiries/{$moved}", ['note' => 'Hello'])->assertOk();

        $url = '/api/enquiries/performance?from=2026-12-14&to=2026-12-20';
        $rows = $this->actingAs($this->admin, 'sanctum')->getJson($url)->assertOk()->json('data');
        $pick = fn (array $r) => \Illuminate\Support\Arr::only($r, ['name', 'won', 'lost', 'win_rate', 'sales', 'followed_up', 'same_day_rate', 'response_minutes', 'open', 'overdue']);
        // Asha answered one after 30 min and one after 48 h: 1 of 2 the same day, (30 + 2880) / 2 = 1455.
        // Ravi was handed one two days old: that is not held against them.
        $this->assertEquals([
            ['name' => 'Asha Nair', 'won' => 1, 'lost' => 1, 'win_rate' => 50.0, 'sales' => 95000, 'followed_up' => 2, 'same_day_rate' => 50.0, 'response_minutes' => 1455, 'open' => 0, 'overdue' => 0],
            ['name' => 'Ravi Menon', 'won' => 0, 'lost' => 0, 'win_rate' => null, 'sales' => 0, 'followed_up' => 1, 'same_day_rate' => null, 'response_minutes' => null, 'open' => 1, 'overdue' => 1],
        ], array_map($pick, $rows));

        $this->assertSame(['Ravi Menon'], array_column($this->actingAs($this->ravi, 'sanctum')->getJson($url)->assertOk()->json('data'), 'name'));
        $this->assertSame([], $this->actingAs($this->makeUser('manager', $this->branch)['user'], 'sanctum')->getJson($url)->assertOk()->json('data'));
        $this->assertNull($this->actingAs($this->admin, 'sanctum')->getJson('/api/enquiries/performance?from=2026-12-01&to=2026-12-13')->json('data.0.win_rate'));
    }
}
