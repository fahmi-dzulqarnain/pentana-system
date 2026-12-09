<?php

namespace Tests\Feature\Notifications;

use App\Models\Activity;
use App\Models\Lunch;
use App\Models\LunchOption;
use App\Models\MealOption;
use App\Models\Payment\PaymentProof;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\ActivityCancelled;
use App\Notifications\ActivityDateConfirmed;
use App\Notifications\ActivityPublished;
use App\Notifications\ActivityReminder;
use App\Notifications\BillReminder;
use App\Notifications\LunchesPublished;
use App\Notifications\LunchPickRemoved;
use App\Notifications\LunchPickSetByAdmin;
use App\Notifications\LunchPublished;
use App\Notifications\LunchVoteNudge;
use App\Notifications\PaymentRejected;
use App\Notifications\PaymentVerified;
use App\Notifications\SupportReplyFromCommittee;
use App\Notifications\SupportReplyFromMember;
use App\Notifications\SupportTicketClosed;
use App\Notifications\SupportTicketOpened;
use App\Notifications\WaitlistPromoted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Tests\TestCase;

class PushTextParityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: Notification, 1: User}> */
    private function notifications(): array
    {
        $member = User::factory()->create(['activated_at' => now()]);

        $lunch = Lunch::factory()->withMenu(null, [MealOption::factory()->create()])->create();
        $otherLunch = Lunch::factory()->withMenu()->create();
        $option = LunchOption::where('lunch_id', $lunch->id)->firstOrFail();

        $activity = Activity::factory()->create(['starts_at' => now()->addWeek(), 'location' => 'HQ', 'title' => 'Hike']);

        $proof = PaymentProof::create([
            'user_id' => $member->id, 'proof_image_path' => 'r.jpg', 'amount_claimed' => 30,
            'status' => 'pending', 'admin_note' => 'Receipt is unreadable',
        ]);

        $ticket = SupportTicket::factory()->create(['user_id' => $member->id]);
        $message = SupportMessage::factory()->create(['support_ticket_id' => $ticket->id, 'from_committee' => true]);

        $cases = [
            new LunchPublished($lunch),
            new LunchesPublished(collect([$lunch, $otherLunch])),
            new LunchVoteNudge($lunch),
            new LunchVoteNudge(collect([$lunch, $otherLunch])),
            new LunchPickSetByAdmin($lunch, $option),
            new LunchPickSetByAdmin($lunch, null),
            new LunchPickRemoved($lunch),
            new ActivityPublished($activity),
            new ActivityDateConfirmed($activity),
            new ActivityReminder($activity),
            new ActivityCancelled($activity),
            new WaitlistPromoted($activity),
            new PaymentVerified($proof),
            new PaymentRejected($proof),
            new BillReminder(45.5, 2),
            new SupportReplyFromCommittee($ticket, $message),
            new SupportReplyFromMember($ticket, $message),
            new SupportTicketOpened($ticket, $message),
            new SupportTicketClosed($ticket),
        ];

        $named = [];
        foreach ($cases as $i => $notification) {
            $named[class_basename($notification).' #'.$i] = [$notification, $member];
        }

        return $named;
    }

    public function test_every_push_notification_has_the_same_text_for_apns_and_fcm(): void
    {
        foreach ($this->notifications() as $name => [$notification, $member]) {
            $apn = $notification->toApn($member);
            $fcm = $notification->toFcm($member)->toArray();

            $this->assertNotSame('', $apn->title, $name);
            $this->assertSame($apn->title, $fcm['notification']['title'], $name.' title');
            $this->assertSame($apn->body, $fcm['notification']['body'], $name.' body');
        }
    }

    public function test_a_member_facing_support_push_carries_the_ticket_id_as_a_string(): void
    {
        $member = User::factory()->create(['activated_at' => now()]);
        $ticket = SupportTicket::factory()->create(['user_id' => $member->id, 'id' => 42]);

        $fcm = (new SupportTicketClosed($ticket))->toFcm($member)->toArray();

        $this->assertSame(['ticket_id' => '42'], $fcm['data']);
    }

    public function test_a_support_push_to_the_committee_carries_no_ticket_id(): void
    {
        $member = User::factory()->create(['activated_at' => now()]);
        $ticket = SupportTicket::factory()->create(['user_id' => $member->id]);
        $message = SupportMessage::factory()->create(['support_ticket_id' => $ticket->id, 'from_committee' => false]);
        $admin = User::factory()->create(['activated_at' => now(), 'is_admin' => true]);

        $fcm = (new SupportTicketOpened($ticket, $message))->toFcm($admin)->toArray();

        $this->assertArrayNotHasKey('data', $fcm);
    }
}
