<?php

namespace Tests\Feature\Availability;

use App\Domain\Availability\Actions\RecordPresence;
use App\Domain\Availability\Queries\PresenceSummary;
use App\Models\User;
use App\Models\UserAvailability;
use App\Models\UserPresenceSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PresenceReconnectTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;
    private RecordPresence $record;
    private string $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00:00', 'Europe/Rome'));
        $this->operator = User::factory()->create(['status' => 'active']);
        $this->actingAs($this->operator);
        $this->record = app(RecordPresence::class);
        $this->connection = hash('sha256', 'reconnection-test-session');
    }

    private function slot(string $start = '08:00:00', string $end = '13:00:00'): UserAvailability
    {
        return UserAvailability::factory()->for($this->operator)->create(['date' => today()->toDateString(), 'starts_at' => $start, 'ends_at' => $end]);
    }

    private function start(UserAvailability $slot, bool $early = false): UserPresenceSession
    {
        $this->record->execute($this->operator, $this->connection, $early ? 'start_early' : 'start', availabilityId: $slot->id);

        return UserPresenceSession::with('intervals')->where('active_user_id', $this->operator->id)->sole();
    }

    private function act(UserPresenceSession $session, string $action, string $time): void
    {
        $this->travelTo(now()->setTimeFromTimeString($time));
        $this->record->execute($this->operator, $this->connection, $action, $session->id);
        $session->refresh();
    }

    public function test_late_heartbeat_recovers_the_same_presence_and_excludes_the_whole_unconfirmed_gap(): void
    {
        $session = $this->start($this->slot());
        $this->act($session, 'heartbeat', '08:01:00');
        $this->travelTo(now()->setTime(8, 3));
        $personal = app(PresenceSummary::class)->personal($this->operator, $this->connection);
        $this->assertTrue($personal['can_reconnect']);
        $this->assertFalse($personal['can_start']);
        $this->assertFalse($personal['login_prompt']);
        $this->act($session, 'heartbeat', '08:04:00');
        $this->assertNull($session->ended_at);
        $this->assertSame('available', $session->state);
        $this->assertSame(60, $session->durations()['available']);
        $this->assertSame('08:00', UserPresenceSession::localTime($session->started_at)->format('H:i'));
        $this->assertDatabaseCount('user_presence_sessions', 1);
        $this->assertCount(2, $session->intervals);
        $this->act($session, 'finish', '08:05:00');
        $this->assertSame(['available' => 120, 'paused' => 0, 'within' => 120, 'extra' => 0], $session->durations());
        $this->assertSame('2 min', app(PresenceSummary::class)->personal($this->operator, $this->connection)['available']);
        $this->assertSame('2 min', app(PresenceSummary::class)->team()->sole()['available']);
    }

    public function test_short_browser_detected_outages_and_duplicate_reconnect_requests_do_not_add_gap_time_or_duplicate_intervals(): void
    {
        $session = $this->start($this->slot());
        $this->act($session, 'heartbeat', '08:01:00');
        $this->act($session, 'reconnect', '08:01:40');
        $this->act($session, 'reconnect', '08:01:40');
        $this->assertSame(60, $session->durations()['available']);
        $this->assertCount(2, $session->intervals);
        $this->act($session, 'finish', '08:02:00');
        $this->assertSame(80, $session->durations()['available']);
    }

    public function test_scheduler_closed_pauses_resume_as_pauses_and_the_offline_gap_is_not_a_pause(): void
    {
        $session = $this->start($this->slot());
        $this->act($session, 'pause', '08:00:40');
        $this->act($session, 'heartbeat', '08:01:00');
        $this->travelTo(now()->setTime(8, 4));
        $this->artisan('presence:expire')->assertSuccessful();
        $this->assertSame('connection_lost', $session->fresh()->end_reason);
        $this->act($session, 'reconnect', '08:05:00');
        $this->assertSame('paused', $session->state);
        $this->act($session, 'resume', '08:05:30');
        $this->act($session, 'finish', '08:06:00');
        $this->assertSame(['available' => 70, 'paused' => 50, 'within' => 70, 'extra' => 0], $session->durations());
    }

    public function test_early_extra_is_retained_and_reconnection_inside_the_slot_counts_as_ordinary_time(): void
    {
        $slot = $this->slot();
        $this->travelTo(now()->setTime(7, 58));
        $session = $this->start($slot, true);
        $this->act($session, 'heartbeat', '07:59:00');
        $this->act($session, 'reconnect', '08:02:00');
        $this->act($session, 'finish', '08:03:00');
        $this->assertSame(['available' => 120, 'paused' => 0, 'within' => 60, 'extra' => 60], $session->durations());
        $this->assertNull($session->extra_confirmed_at);
    }

    public function test_reconnection_after_slot_end_still_requires_extra_confirmation_and_never_backfills_waiting_time(): void
    {
        $slot = $this->slot('08:00:00', '08:02:00');
        $this->travelTo(now()->setTime(7, 58));
        $session = $this->start($slot, true);
        foreach (['07:59:00', '08:00:00', '08:01:00'] as $time) {
            $this->act($session, 'heartbeat', $time);
        }
        $this->act($session, 'heartbeat', '08:04:00');
        $this->assertSame('awaiting_confirmation', $session->state);
        $this->assertNull($session->extra_confirmed_at);
        $this->assertSame(['available' => 180, 'paused' => 0, 'within' => 60, 'extra' => 120], $session->durations());
        $this->act($session, 'extend', '08:04:30');
        $this->act($session, 'finish', '08:05:30');
        $this->assertSame(['available' => 240, 'paused' => 0, 'within' => 60, 'extra' => 180], $session->durations());
    }

    public function test_confirmed_extra_resumes_without_counting_a_disconnection_twice(): void
    {
        $session = $this->start($this->slot('08:00:00', '08:01:00'));
        $this->act($session, 'heartbeat', '08:00:30');
        $this->act($session, 'extend', '08:01:00');
        $this->act($session, 'heartbeat', '08:01:30');
        $confirmedAt = $session->extra_confirmed_at;
        $this->act($session, 'reconnect', '08:04:00');
        $this->assertSame($confirmedAt, $session->extra_confirmed_at);
        $this->act($session, 'finish', '08:04:30');
        $this->assertSame(['available' => 120, 'paused' => 0, 'within' => 60, 'extra' => 60], $session->durations());
    }

    public function test_a_short_outage_across_slot_end_does_not_confirm_the_unseen_tail_of_the_slot(): void
    {
        $session = $this->start($this->slot('08:00:00', '08:02:00'));
        $this->act($session, 'heartbeat', '08:01:40');
        $this->act($session, 'reconnect', '08:02:20');
        $this->assertSame('awaiting_confirmation', $session->state);
        $this->assertSame(['available' => 100, 'paused' => 0, 'within' => 100, 'extra' => 0], $session->durations());
        $this->act($session, 'extend', '08:02:30');
        $this->act($session, 'finish', '08:03:00');
        $this->assertSame(['available' => 130, 'paused' => 0, 'within' => 100, 'extra' => 30], $session->durations());
    }

    public function test_next_slot_and_midnight_are_not_recovered_by_old_requests(): void
    {
        $slot = $this->slot('08:00:00', '08:02:00');
        $next = $this->slot('08:04:00', '13:00:00');
        $session = $this->start($slot);
        $this->act($session, 'heartbeat', '08:01:00');
        $this->act($session, 'extend', '08:02:00');
        $this->act($session, 'reconnect', '08:05:00');
        $this->assertNotNull($session->ended_at);
        $this->assertFalse(app(PresenceSummary::class)->personal($this->operator, $this->connection)['can_reconnect']);
        $current = $this->start($next);
        $before = $current->getAttributes();
        foreach (['heartbeat', 'reconnect', 'finish'] as $action) {
            $this->act($session, $action, '08:05:20');
            $this->assertSame($before, $current->fresh()->getAttributes());
        }
        $this->record->logout($this->operator, $this->connection);
        $lateSlot = $this->slot('23:58:00', '23:59:00');
        $this->travelTo(now()->setTime(23, 58));
        $late = $this->start($lateSlot);
        $this->act($late, 'extend', '23:59:00');
        $this->act($late, 'heartbeat', '23:59:20');
        $this->travelTo(now()->addDay()->startOfDay()->addMinutes(4));
        $this->record->execute($this->operator, $this->connection, 'reconnect', $late->id);
        $this->assertNotNull($late->fresh()->ended_at);
        $this->assertSame(20, $late->fresh()->durations()['extra']);
    }

    public function test_wrong_connections_and_other_users_cannot_recover_the_presence(): void
    {
        $session = $this->start($this->slot());
        $this->act($session, 'heartbeat', '08:01:00');
        $this->travelTo(now()->setTime(8, 4));
        $this->artisan('presence:expire')->assertSuccessful();
        $before = $session->fresh()->getAttributes();
        try {
            $this->record->execute($this->operator, hash('sha256', 'another-browser'), 'reconnect', $session->id);
            $this->fail('A different browser recovered the presence.');
        } catch (ValidationException) {
            $this->assertSame($before, $session->fresh()->getAttributes());
        }
        $this->record->execute(User::factory()->create(), $this->connection, 'reconnect', $session->id);
        $this->assertSame($before, $session->fresh()->getAttributes());
        $this->assertDatabaseCount('user_presence_sessions', 1);
    }

    public function test_explicit_finish_logout_correction_and_deletion_cannot_be_undone_by_reconnection(): void
    {
        $slot = $this->slot();
        foreach (['manual', 'logout', 'admin_corrected', 'delete'] as $reason) {
            $session = $this->start($slot);
            $this->travelTo(now()->addMinutes(3));
            $this->artisan('presence:expire')->assertSuccessful();
            if ($reason === 'manual') {
                $this->record->execute($this->operator, $this->connection, 'finish', $session->id);
            } elseif ($reason === 'logout') {
                $this->record->logout($this->operator, $this->connection);
            } elseif ($reason === 'delete') {
                $session->delete();
            } else {
                $session->refresh()->update(['end_reason' => $reason]);
            }
            $this->record->execute($this->operator, $this->connection, 'reconnect', $session->id);
            if ($reason === 'delete') {
                $this->assertModelMissing($session);
            } else {
                $this->assertSame($reason, $session->fresh()->end_reason);
                $this->assertNull($session->fresh()->active_user_id);
            }
        }
    }

    public function test_daily_totals_keep_earlier_sessions_and_sum_seconds_before_formatting(): void
    {
        $slot = $this->slot();
        $first = $this->start($slot);
        $this->act($first, 'finish', '08:00:40');
        $second = $this->start($slot);
        $this->act($second, 'finish', '08:01:20');
        $personal = app(PresenceSummary::class)->personal($this->operator, $this->connection);
        $this->assertSame('1 min', $personal['available']);
        $this->assertTrue($personal['has_presence_today']);
        $summary = app(PresenceSummary::class);
        $this->assertSame($personal['available'], $summary->team()->sole()['available']);
        $this->assertSame($personal['available'], $summary->historyDay(UserPresenceSession::with('intervals', 'user')->get())['available']);
        $this->travelTo(now()->addDay());
        $this->assertSame('0 min', $summary->personal($this->operator, $this->connection)['available']);
        $this->assertFalse($summary->personal($this->operator, $this->connection)['has_presence_today']);
    }

    public function test_real_reconnect_endpoint_accepts_only_the_authenticated_presence_and_ignores_client_durations(): void
    {
        $slot = $this->slot();
        $this->postJson(route('presence.update'), ['action' => 'start', 'availability_id' => $slot->id])->assertOk();
        $session = UserPresenceSession::sole();
        $this->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        $this->travelTo(now()->addMinute());
        $this->postJson(route('presence.update'), ['action' => 'heartbeat', 'presence_id' => $session->id])->assertOk();
        $this->travelTo(now()->addSeconds(30));
        $this->postJson(route('presence.update'), ['action' => 'reconnect', 'presence_id' => $session->id,
            'available' => 99999, 'extra_confirmed_at' => 1, 'user_id' => 99999, 'started_at' => 1])
            ->assertOk()->assertJsonPath('available', '1 min')->assertJsonPath('extra', '0 min')
            ->assertJsonPath('session_id', $session->id)->assertJsonPath('can_reconnect', false)->assertJsonMissingPath('connection_hash');
        $this->assertNull($session->fresh()->extra_confirmed_at);
        $this->assertDatabaseCount('user_presence_sessions', 1);
        $this->postJson(route('presence.update'), ['action' => 'reconnect'])->assertUnprocessable();
        $this->assertSame(60, $session->fresh()->durations()['available']);
    }

    public function test_personal_banner_matches_daily_history_when_the_last_session_has_no_early_extra(): void
    {
        $slot = $this->slot('08:00:00', '14:00:00');
        $this->travelTo(now()->setTime(10, 53));
        foreach ([['07:51:30', '08:19:30'], ['08:20:00', null]] as [$start, $end]) {
            $startedAt = now()->setTimeFromTimeString($start)->timestamp;
            $endedAt = $end === null ? null : now()->setTimeFromTimeString($end)->timestamp;
            $session = UserPresenceSession::create([
                'user_id' => $this->operator->id, 'active_user_id' => $end === null ? $this->operator->id : null,
                'availability_id' => $slot->id, 'date' => today()->toDateString(), 'connection_hash' => $this->connection,
                'scheduled_start_at' => now()->setTime(8, 0)->timestamp, 'scheduled_end_at' => now()->setTime(14, 0)->timestamp,
                'extension_deadline_at' => now()->addDay()->startOfDay()->timestamp,
                'started_at' => $startedAt, 'last_seen_at' => $endedAt ?? now()->timestamp,
                'ended_at' => $endedAt, 'end_reason' => $end === null ? null : 'connection_lost', 'state' => $end === null ? 'available' : 'closed',
            ]);
            $session->intervals()->create(['kind' => 'available', 'started_at' => $startedAt, 'ended_at' => $endedAt]);
        }
        $summary = app(PresenceSummary::class);
        $personal = $summary->personal($this->operator, $this->connection);
        $this->assertSame('3 h 1 min', $personal['available']);
        $this->assertSame('8 min', $personal['extra']);
        $this->assertSame($personal['available'], $summary->team()->sole()['available']);
        $day = $summary->historyDay(UserPresenceSession::with('user', 'intervals')->get());
        $this->assertSame($personal['available'], $day['available']);
        $this->assertSame($personal['extra'], $day['extra']);
    }

    public function test_a_newer_manual_record_prevents_old_automatic_presence_from_returning(): void
    {
        $session = $this->start($this->slot());
        $this->act($session, 'heartbeat', '08:01:00');
        $this->travelTo(now()->setTime(8, 4));
        $manual = $session->replicate()->fill([
            'active_user_id' => null, 'started_at' => now()->setTime(8, 2)->timestamp,
            'last_seen_at' => now()->setTime(8, 3)->timestamp, 'ended_at' => now()->setTime(8, 3)->timestamp,
            'state' => 'closed', 'end_reason' => 'admin_created',
        ]);
        $manual->save();
        $manual->intervals()->create(['kind' => 'available', 'started_at' => $manual->started_at, 'ended_at' => $manual->ended_at]);
        $this->record->execute($this->operator, $this->connection, 'reconnect', $session->id);
        $this->assertNull($session->fresh()->active_user_id);
        $this->assertNotNull($session->fresh()->ended_at);
        $this->assertSame('admin_created', $manual->fresh()->end_reason);
        $this->assertSame(60, $session->fresh()->durations()['available']);
    }
}
