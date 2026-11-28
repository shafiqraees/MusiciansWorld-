<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Services\MicrosoftCalendarService;
use Illuminate\Console\Command;

class SyncBookingCalendars extends Command
{
    protected $signature = 'mwcn:sync-booking-calendars {--all : Sync every paid booking, even if it already looks synced}';

    protected $description = 'Push paid and active pending Studio A bookings to the Microsoft booking calendar';

    public function handle(MicrosoftCalendarService $calendar): int
    {
        $query = Booking::query()
            ->with('resource')
            ->where(function ($bookings): void {
                $bookings->where('payment_status', 'paid')
                    ->orWhere(fn ($pending) => $pending->where('status', 'pending_payment')->where('hold_expires_at', '>', now()));
            })
            ->whereNotIn('status', ['cancelled', 'refunded', 'failed', 'expired']);

        if (! $this->option('all')) {
            $query->where(function ($pending): void {
                $pending->whereNull('calendar_event_id')
                    ->orWhere('calendar_sync_status', '!=', 'synced')
                    ->orWhereNull('calendar_sync_status');
            });
        }

        $bookings = $query->orderBy('id')->get();
        if ($bookings->isEmpty()) {
            $this->info('No paid bookings need calendar sync.');

            return self::SUCCESS;
        }

        $synced = 0;
        $failed = 0;
        foreach ($bookings as $booking) {
            $calendar->syncBooking($booking->fresh('resource'));
            $fresh = $booking->fresh();
            if ($fresh->calendar_sync_status === 'synced') {
                $synced++;
                $this->line('Synced '.$fresh->reference);
            } else {
                $failed++;
                $this->error('Failed '.$fresh->reference.': '.($fresh->calendar_sync_error ?: 'unknown error'));
            }
        }

        $this->info("Done. Synced {$synced}. Failed {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
