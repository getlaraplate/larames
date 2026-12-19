<?php

declare(strict_types=1);

namespace Laraplate\MES\Listeners;

use function user_class;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Laraplate\MES\Events\OutOfToleranceMeasured;
use Laraplate\MES\Notifications\OutOfToleranceNotification;

/**
 * Notifies the configured recipients when a probe measured a value outside the
 * limits of its characteristic. Runs on the MES queue; recipients are resolved by role from config.
 */
final class NotifyOutOfTolerance implements ShouldQueue
{
    use InteractsWithQueue;

    public function viaConnection(): string
    {
        return config()->string('mes.queue.connection');
    }

    public function viaQueue(): string
    {
        return config()->string('mes.queue.name');
    }

    public function handle(OutOfToleranceMeasured $event): void
    {
        $recipients = $this->recipients();

        if ($recipients->isEmpty()) {
            return;
        }

        // A drifting process measures out of tolerance every few seconds: one notification per signal and characteristic per window (a window of 0 or less turns the throttle off).
        $window = config()->integer('mes.quality.out_of_tolerance_notify_seconds');

        if ($window > 0 && ! Cache::add("mes:oot:{$event->signal_id}:{$event->characteristic}", 1, $window)) {
            return;
        }

        Notification::send($recipients, new OutOfToleranceNotification($event, $this->characteristicLabel($event)));
    }

    /**
     * @return Collection<int, \Laraplate\Core\Models\User>
     */
    private function recipients(): Collection
    {
        /** @var array<int, string> $roles */
        $roles = config('mes.notifications.out_of_tolerance.recipients.roles', []);

        if ($roles === []) {
            return new Collection();
        }

        return user_class()::query()->role($roles)->get();
    }

    private function characteristicLabel(OutOfToleranceMeasured $event): string
    {
        return $event->characteristic;
    }
}
