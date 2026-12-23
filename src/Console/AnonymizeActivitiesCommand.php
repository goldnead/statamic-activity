<?php

namespace Goldnead\Activity\Console;

use Goldnead\Activity\Models\Activity;
use Goldnead\Activity\Support\Settings;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Erasure without amnesia: the personal fields go, the countable fact stays.
 * This is what a deletion request should usually do to a ledger — the fact that
 * *a* purchase happened is business record, the identity behind it is not.
 */
class AnonymizeActivitiesCommand extends Command
{
    protected $signature = 'activity:anonymize
                            {--contact= : Anonymise everything belonging to a contact uuid}
                            {--user= : Anonymise everything belonging to a user id}
                            {--anonymous-id= : Anonymise everything belonging to a pseudonymous visitor id}
                            {--days= : Anonymise everything older than N days (defaults to the configured window)}
                            {--dry-run : Report what would be anonymised without writing}';

    protected $description = 'Strip personal fields from activities while keeping the facts.';

    public function handle(): int
    {
        $query = Activity::withoutGlobalScopes();
        $targeted = false;

        if ($contact = $this->option('contact')) {
            $query->where('contact_uuid', $contact);
            $targeted = true;
        }

        if ($user = $this->option('user')) {
            $query->where('user_id', $user);
            $targeted = true;
        }

        if ($anonymousId = $this->option('anonymous-id')) {
            $query->where('anonymous_id', $anonymousId);
            $targeted = true;
        }

        // An explicit --days always applies, and must be a whole number of at
        // least one: `(int) 'abc'` is 0, and a window of zero is "everything".
        // The configured window is only the default of the age sweep. It must
        // not narrow a request aimed at one person, or an erasure silently
        // skips every recent row of that person while reporting success.
        $days = $this->option('days');
        $source = '--days';

        if ($days === null && ! $targeted) {
            // Up to 1.7 the Settings page stored this window per brand, and the
            // stored value beat the config. While such a row is left, the
            // number in the config was never the one in force. Running on it
            // could strip rows that were meant to stay, for good.
            if ($this->hasWindowFromSettingsPage()) {
                $this->components->error(
                    'An anonymisation window from the old Settings page is still stored in brand_settings. '
                    .'Set ACTIVITY_ANONYMIZE_AFTER_DAYS and delete the stored rows (see the 1.8.0 changelog), or pass --days. '
                    .'Nothing was anonymised.'
                );

                return self::FAILURE;
            }

            $days = config('activity.retention.anonymize_after_days');
            $source = 'activity.retention.anonymize_after_days';

            // `ACTIVITY_ANONYMIZE_AFTER_DAYS=` in an .env file arrives as ''.
            if ($days === '') {
                $days = null;
            }
        }

        if ($days !== null && ! Settings::isWindow($days)) {
            $this->components->error($source.' must be a whole number of at least 1.');

            return self::FAILURE;
        }

        if ($days !== null) {
            $query->where('occurred_at', '<', Carbon::now()->subDays((int) $days));
            $targeted = true;
        }

        if (! $targeted) {
            $this->components->error('Nothing selected. Pass --contact, --user, --anonymous-id or --days.');

            return self::FAILURE;
        }

        // Rows already stripped must not be counted or rewritten again, so a
        // repeated run is a no-op rather than a fresh sweep.
        $query->where('anonymized', false);

        $count = (clone $query)->count();

        if ($count === 0) {
            $this->components->info('Nothing to anonymise.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->components->info('Would anonymise '.$count.' activities.');

            return self::SUCCESS;
        }

        $done = Activity::mutable(fn () => $this->strip($query));

        if ($done !== $count) {
            $this->components->warn('Counted '.$count.' activities but rewrote '.$done.'.');
        }

        $this->components->info('Anonymised '.$done.' activities.');

        return self::SUCCESS;
    }

    protected function hasWindowFromSettingsPage(): bool
    {
        return Schema::hasTable('brand_settings')
            && DB::table('brand_settings')
                ->where('namespace', Settings::settingsNamespace())
                ->where('key', 'retention.anonymize_after_days')
                ->exists();
    }

    protected function strip(Builder $query): int
    {
        return $query->update([
            'contact_uuid' => null,
            'user_id' => null,
            'anonymous_id' => null,
            'session_id' => null,
            'actor_id' => null,
            'properties' => null,
            'context' => null,
            'anonymized' => true,
        ]);
    }
}
