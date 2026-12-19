<?php

declare(strict_types=1);

use function Pest\Laravel\travel;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Laraplate\Core\Models\Role;
use Laraplate\MES\Events\OutOfToleranceMeasured;
use Laraplate\MES\Listeners\NotifyOutOfTolerance;
use Laraplate\MES\Notifications\OutOfToleranceNotification;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    MesTestHelpers::makeCompany();
    Cache::flush();
    Notification::fake();
    config(['mes.notifications.out_of_tolerance.recipients.roles' => ['quality']]);
    user_class()::factory()->create()->assignRole(Role::findOrCreate('quality', 'web'));
});

function outOfTolerance(int $signal_id = 1, string $characteristic = 'diameter'): OutOfToleranceMeasured
{
    return new OutOfToleranceMeasured(1, null, $signal_id, $characteristic, 12.5, 9.0, 11.0);
}

it('sends one notification for 50 out-of-tolerance samples of the same signal and characteristic', function (): void {
    $listener = new NotifyOutOfTolerance();

    for ($i = 0; $i < 50; $i++) {
        $listener->handle(outOfTolerance());
    }

    Notification::assertSentTimes(OutOfToleranceNotification::class, 1);
});

it('notifies again for another signal or characteristic, and once the window has passed', function (): void {
    config(['mes.quality.out_of_tolerance_notify_seconds' => 600]);
    $listener = new NotifyOutOfTolerance();

    $listener->handle(outOfTolerance());
    $listener->handle(outOfTolerance(2));
    $listener->handle(outOfTolerance(1, 'length'));
    Notification::assertSentTimes(OutOfToleranceNotification::class, 3);

    travel(601)->seconds();
    $listener->handle(outOfTolerance());

    Notification::assertSentTimes(OutOfToleranceNotification::class, 4);
});

it('does not take the window when nobody would be notified', function (): void {
    config(['mes.notifications.out_of_tolerance.recipients.roles' => []]);
    new NotifyOutOfTolerance()->handle(outOfTolerance());

    config(['mes.notifications.out_of_tolerance.recipients.roles' => ['quality']]);
    new NotifyOutOfTolerance()->handle(outOfTolerance());

    Notification::assertSentTimes(OutOfToleranceNotification::class, 1);
});

it('notifies every time when the window is 0 or less', function (): void {
    config(['mes.quality.out_of_tolerance_notify_seconds' => 0]);
    $listener = new NotifyOutOfTolerance();

    $listener->handle(outOfTolerance());
    $listener->handle(outOfTolerance());

    Notification::assertSentTimes(OutOfToleranceNotification::class, 2);
});
