<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Resource;
use App\Services\MicrosoftCalendarService;
use App\Services\StripeService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Stripe\Checkout\Session;
use Tests\TestCase;

class MicrosoftCalendarBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_a_paid_booking_is_posted_to_the_booking_mailbox_calendar(): void
    {
        config([
            'services.microsoft.tenant_id' => 'tenant-test',
            'services.microsoft.client_id' => 'client-test',
            'services.microsoft.client_secret' => 'secret-test',
            'services.microsoft.studio_calendar' => 'booking@wavemakerconcepts.com',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
            'https://graph.microsoft.com/*' => Http::response(['id' => 'AAMk-booking'], 201),
        ]);

        $studio = Resource::where('slug', 'studio-a')->firstOrFail();
        $studio->update(['calendar_id' => 'AAMkADZhYmQ3MGZjLWQ4M2UtNDU0My1hMGU2LWZlNTczOTU0ZTAzZ']);
        $starts = now()->addDays(3)->setTime(18, 0);
        $booking = Booking::create([
            'reference' => 'BKG-CAL-1',
            'resource_id' => $studio->id,
            'service_type' => 'studio_booking',
            'starts_at' => $starts,
            'ends_at' => $starts->copy()->addHours(2),
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'subtotal_cents' => 8000,
            'discount_cents' => 0,
            'total_cents' => 8000,
            'customer_name' => 'Rachel Hester',
            'customer_email' => 'rachel@example.com',
            'customer_phone' => '480-565-6708',
            'notes' => 'Bring cables',
            'meta' => [
                'from' => $starts->format('m/d/Y g:i A'),
                'to' => $starts->copy()->addHours(2)->format('m/d/Y g:i A'),
                'rate' => 'standard',
                'hourly_cents' => 4000,
            ],
            'calendar_event_id' => 'calendar_demo_DEMO-BKG-1001',
            'calendar_sync_status' => 'pending',
        ]);

        app(MicrosoftCalendarService::class)->syncBooking($booking->fresh('resource'));

        $booking->refresh();
        $this->assertSame('synced', $booking->calendar_sync_status);
        $this->assertSame('AAMk-booking', $booking->calendar_event_id);
        Http::assertSent(function (Request $request) use ($starts): bool {
            $body = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://graph.microsoft.com/v1.0/users/booking%40wavemakerconcepts.com/calendar/events'
                && ($body['subject'] ?? null) === 'Studio A — Rachel Hester [BKG-CAL-1]'
                && ($body['start']['dateTime'] ?? null) === $starts->format('Y-m-d\TH:i:s')
                && ($body['end']['dateTime'] ?? null) === $starts->copy()->addHours(2)->format('Y-m-d\TH:i:s')
                && ($body['start']['timeZone'] ?? null) === 'America/Phoenix'
                && str_contains((string) ($body['location']['displayName'] ?? ''), 'Studio A')
                && str_contains((string) ($body['body']['content'] ?? ''), 'Reference: BKG-CAL-1')
                && str_contains((string) ($body['body']['content'] ?? ''), 'Name: Rachel Hester')
                && str_contains((string) ($body['body']['content'] ?? ''), 'Email: rachel@example.com')
                && str_contains((string) ($body['body']['content'] ?? ''), 'Phone: 480-565-6708')
                && str_contains((string) ($body['body']['content'] ?? ''), 'Total: $80.00')
                && str_contains((string) ($body['body']['content'] ?? ''), 'Notes: Bring cables')
                && str_contains((string) ($body['body']['content'] ?? ''), 'Payment: Paid')
                && ($body['showAs'] ?? null) === 'busy';
        });
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'users/AAMk'));
    }

    public function test_confirm_and_pay_posts_a_pending_hold_to_the_booking_calendar(): void
    {
        config([
            'services.microsoft.tenant_id' => 'tenant-test',
            'services.microsoft.client_id' => 'client-test',
            'services.microsoft.client_secret' => 'secret-test',
            'services.microsoft.studio_calendar' => 'booking@wavemakerconcepts.com',
            'mail.min_seconds_between_sends' => 0,
        ]);
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
            'https://graph.microsoft.com/*' => Http::response(['id' => 'AAMk-pending'], 201),
        ]);
        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('bookingCheckout')->once()->andReturn(Session::constructFrom([
                'id' => 'cs_test_calendar',
                'url' => 'https://checkout.stripe.test/calendar',
            ]));
        });

        $this->postJson(route('booking.store'), [
            'resourceId' => 'studio-a',
            'from' => '2027-04-12T18:00',
            'to' => '2027-04-12T20:00',
            'name' => 'Rachel Hester',
            'email' => 'rachel.calendar@example.com',
            'phone' => '480-565-6708',
            'notes' => 'Hold for calendar',
        ])->assertOk();

        $booking = Booking::where('customer_email', 'rachel.calendar@example.com')->latest('id')->first();
        $this->assertNotNull($booking);
        $this->assertSame('pending_payment', $booking->status);
        $this->assertSame('synced', $booking->calendar_sync_status);
        $this->assertSame('AAMk-pending', $booking->calendar_event_id);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->method() === 'POST'
                && str_contains($request->url(), 'booking%40wavemakerconcepts.com/calendar/events')
                && str_starts_with((string) ($body['subject'] ?? ''), 'PENDING PAYMENT · Studio A — Rachel Hester')
                && ($body['showAs'] ?? null) === 'tentative'
                && str_contains((string) ($body['body']['content'] ?? ''), 'Payment: Pending')
                && str_contains((string) ($body['body']['content'] ?? ''), 'rachel.calendar@example.com');
        });
    }
}
