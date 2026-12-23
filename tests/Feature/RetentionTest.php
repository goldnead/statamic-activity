<?php

use Goldnead\Activity\Facades\Activity;
use Goldnead\Activity\Models\Activity as ActivityModel;
use Goldnead\BrandContext\Facades\BrandContext;
use Goldnead\IdentityContracts\Identity;
use Illuminate\Support\Facades\DB;

it('defaults to a 365 day window when nothing is configured', function (): void {
    expect(config('activity.retention.days'))->toBe(365);

    Activity::record('account.login', ['occurred_at' => now()->subDays(400)]);
    Activity::record('account.login', ['occurred_at' => now()->subDays(10)]);

    $this->artisan('activity:prune')->assertSuccessful();

    expect(ActivityModel::count())->toBe(1);
});

it('refuses a window of zero or less and deletes nothing', function (mixed $value): void {
    Activity::record('account.login', ['occurred_at' => now()->subDays(400)]);
    Activity::record('account.login', ['occurred_at' => now()->subDays(1)]);

    config()->set('activity.retention.days', $value);
    $this->artisan('activity:prune')->assertFailed();

    expect(ActivityModel::count())->toBe(2);
    // true: `(int) true` wäre ein Tag. PHP_INT_MAX: subDays() kippt damit in die Zukunft.
})->with([0, -5, '0', 'abc', '1.5', '', true, PHP_INT_MAX]);

it('refuses a zero --days override whatever the config says', function (): void {
    Activity::record('account.login', ['occurred_at' => now()->subDays(400)]);

    $this->artisan('activity:prune', ['--days' => 0])->assertFailed();

    expect(ActivityModel::count())->toBe(1);
});

it('refuses a per-type window of zero and deletes nothing', function (): void {
    config()->set('activity.retention.per_event_type', ['marketing.email_opened' => 0]);
    Activity::record('marketing.email_opened', ['occurred_at' => now()->subDays(1)]);
    Activity::record('account.login', ['occurred_at' => now()->subDays(400)]);

    $this->artisan('activity:prune')->assertFailed();

    expect(ActivityModel::count())->toBe(2);
});

it('keeps a type forever when its own window is null', function (): void {
    config()->set('activity.retention.per_event_type', ['marketing.email_opened' => null]);
    Activity::record('marketing.email_opened', ['occurred_at' => now()->subDays(400)]);
    Activity::record('account.login', ['occurred_at' => now()->subDays(400)]);

    $this->artisan('activity:prune')->assertSuccessful();

    expect(ActivityModel::pluck('event_type')->all())->toBe(['marketing.email_opened']);
});

it('keeps everything when retention is explicitly set to null', function (): void {
    config()->set('activity.retention.days', null);
    Activity::record('account.login', ['occurred_at' => now()->subYears(5)]);

    $this->artisan('activity:prune')->assertSuccessful();

    expect(ActivityModel::count())->toBe(1);
});

it('deletes activities past the global window', function (): void {
    Activity::record('account.login', ['occurred_at' => now()->subDays(400)]);
    Activity::record('account.login', ['occurred_at' => now()->subDays(10)]);

    $this->artisan('activity:prune', ['--days' => 365])->assertSuccessful();

    expect(ActivityModel::count())->toBe(1);
});

it('lets a per-type window win over the global one', function (): void {
    config()->set('activity.retention.days', 365);
    config()->set('activity.retention.per_event_type', ['marketing.email_opened' => 30]);

    Activity::record('marketing.email_opened', ['occurred_at' => now()->subDays(60)]);
    Activity::record('commerce.purchase_completed', ['occurred_at' => now()->subDays(60)]);

    $this->artisan('activity:prune')->assertSuccessful();

    expect(ActivityModel::count())->toBe(1)
        ->and(ActivityModel::first()->event_type)->toBe('commerce.purchase_completed');
});

it('reports without deleting on a dry run', function (): void {
    Activity::record('account.login', ['occurred_at' => now()->subDays(400)]);

    $this->artisan('activity:prune', ['--days' => 30, '--dry-run' => true])->assertSuccessful();

    expect(ActivityModel::count())->toBe(1);
});

it('strips personal fields but keeps the fact when anonymising a contact', function (): void {
    Activity::record('commerce.purchase_completed', [
        'actor' => Identity::user(9, 'gone@example.com', 'Gone', 'c-9'),
        'session_id' => 'sess-1',
        'properties' => ['amount' => 4900],
        'context' => ['page_url' => 'https://example.com/checkout'],
    ]);

    $this->artisan('activity:anonymize', ['--contact' => 'c-9'])->assertSuccessful();

    $activity = ActivityModel::first();

    expect(ActivityModel::count())->toBe(1)
        ->and($activity->event_type)->toBe('commerce.purchase_completed')
        ->and($activity->occurred_at)->not->toBeNull()
        ->and($activity->contact_uuid)->toBeNull()
        ->and($activity->user_id)->toBeNull()
        ->and($activity->session_id)->toBeNull()
        ->and($activity->actor_id)->toBeNull()
        ->and($activity->properties)->toBeNull()
        ->and($activity->context)->toBeNull()
        ->and($activity->anonymized)->toBeTrue();
});

it('anonymises by user id and by age', function (): void {
    Activity::record('account.login', ['actor' => Identity::user(11), 'occurred_at' => now()->subDays(500)]);
    Activity::record('account.login', ['actor' => Identity::user(12), 'occurred_at' => now()->subDay()]);

    $this->artisan('activity:anonymize', ['--days' => 365])->assertSuccessful();

    expect(ActivityModel::where('anonymized', true)->count())->toBe(1)
        ->and(ActivityModel::where('user_id', 12)->count())->toBe(1);
});

it('is a no-op on a second anonymisation run', function (): void {
    Activity::record('account.login', ['actor' => Identity::user(13, contactUuid: 'c-13')]);

    $this->artisan('activity:anonymize', ['--contact' => 'c-13'])->assertSuccessful();
    $this->artisan('activity:anonymize', ['--contact' => 'c-13'])
        ->expectsOutputToContain('Nothing to anonymise')
        ->assertSuccessful();
});

it('refuses to anonymise without a selection', function (): void {
    $this->artisan('activity:anonymize')->assertFailed();
});

it('anonymises every row of a targeted contact, whatever the configured window', function (): void {
    config()->set('activity.retention.anonymize_after_days', 365);

    Activity::record('account.login', ['actor' => Identity::user(21, contactUuid: 'c-21'), 'occurred_at' => now()->subDay()]);
    Activity::record('account.login', ['actor' => Identity::user(21, contactUuid: 'c-21'), 'occurred_at' => now()->subDays(500)]);

    $this->artisan('activity:anonymize', ['--contact' => 'c-21'])->assertSuccessful();

    expect(ActivityModel::where('contact_uuid', 'c-21')->count())->toBe(0)
        ->and(ActivityModel::where('anonymized', true)->count())->toBe(2);
});

it('still ages out by the configured window when nothing is targeted', function (): void {
    config()->set('activity.retention.anonymize_after_days', 365);

    Activity::record('account.login', ['actor' => Identity::user(22), 'occurred_at' => now()->subDays(500)]);
    Activity::record('account.login', ['actor' => Identity::user(23), 'occurred_at' => now()->subDay()]);

    $this->artisan('activity:anonymize')->assertSuccessful();

    expect(ActivityModel::where('anonymized', true)->count())->toBe(1)
        ->and(ActivityModel::where('user_id', 23)->count())->toBe(1)
        ->and(ActivityModel::where('user_id', 22)->count())->toBe(0);
});

it('refuses a configured window that is not a whole number of at least one and rewrites nothing', function (mixed $value): void {
    config()->set('activity.retention.anonymize_after_days', $value);

    Activity::record('account.login', ['actor' => Identity::user(25), 'occurred_at' => now()->subDay()]);

    $this->artisan('activity:anonymize')->assertFailed();

    expect(ActivityModel::where('anonymized', true)->count())->toBe(0);
})->with([0, '0', 'abc', -3, false, true, PHP_INT_MAX]);

it('treats an empty configured window as no window', function (): void {
    config()->set('activity.retention.anonymize_after_days', '');

    Activity::record('account.login', ['actor' => Identity::user(26), 'occurred_at' => now()->subDays(900)]);

    $this->artisan('activity:anonymize')->assertFailed();

    expect(ActivityModel::where('anonymized', true)->count())->toBe(0);
});

it('stops the age run while a window from the old Settings page is still stored', function (): void {
    config()->set('activity.retention.anonymize_after_days', 30);

    $stored = DB::table('brand_settings')->insertGetId([
        'brand_id' => BrandContext::currentId(),
        'namespace' => 'activity',
        'key' => 'retention.anonymize_after_days',
        'value' => json_encode(365),
    ]);

    Activity::record('account.login', ['actor' => Identity::user(28, contactUuid: 'c-28'), 'occurred_at' => now()->subDays(100)]);
    Activity::record('account.login', ['actor' => Identity::user(29), 'occurred_at' => now()->subDays(100)]);
    $anonymised = fn (): int => ActivityModel::where('anonymized', true)->count();

    $this->artisan('activity:anonymize')->assertFailed();
    expect($anonymised())->toBe(0);

    // Eine Löschbitte und eine ausdrückliche Frist hängen nicht an der alten Zahl.
    $this->artisan('activity:anonymize', ['--contact' => 'c-28'])->assertSuccessful();
    expect($anonymised())->toBe(1);
    $this->artisan('activity:anonymize', ['--days' => 365])->assertSuccessful();
    expect($anonymised())->toBe(1);

    DB::table('brand_settings')->delete($stored);
    $this->artisan('activity:anonymize')->assertSuccessful();
    expect($anonymised())->toBe(2);
});

it('refuses a --days that is not a whole number of at least one and rewrites nothing', function (string $value): void {
    Activity::record('account.login', ['actor' => Identity::user(24), 'occurred_at' => now()->subDay()]);

    $this->artisan('activity:anonymize', ['--days' => $value])->assertFailed();

    expect(ActivityModel::where('anonymized', true)->count())->toBe(0);
})->with(['0', 'abc', '-5', '1.5']);
