@php
    use App\Enums\MigrationStatus;

    // A run that is paused on a question is not broken; say so.
    $paused = $run?->status === \App\Enums\RunStatus::Waiting;
    $downAt = $migration->stateGet('window.down_at');
    $goLive = (bool) $migration->stateGet('golive.started');

    [$heading, $text] = match ($status) {
        MigrationStatus::Draft => [
            'Nothing has been changed yet',
            'Review the checks below, then start the rehearsal. The rehearsal builds the site on the new server and imports a trial copy of the database. The old site is only read, so there is no downtime.',
        ],
        MigrationStatus::Rehearsing => [
            match (true) {
                $busy => 'The rehearsal is running',
                $paused => 'The rehearsal is waiting for you',
                default => 'The rehearsal has stopped',
            },
            $busy
                ? 'The site is being built on the new server. The old site is only read and stays live.'
                : 'The old site has not been changed and is still live. Deal with the step marked below, then carry on from it.',
        ],
        MigrationStatus::Rehearsed => [
            'The new site is built and waiting',
            'It holds a trial copy of the database. Its scheduler, Horizon, cron entries and queue workers are switched off, so it does no background work. The old site is still live and unchanged.',
        ],
        MigrationStatus::Finalizing => [
            match (true) {
                $busy => 'The final cutover is running',
                $paused => 'The final cutover is waiting for you',
                default => 'The final cutover has stopped',
            },
            match (true) {
                $goLive => 'The new site has started going live on the new server. The old site is in maintenance mode.',
                (bool) $downAt => 'The old site is in maintenance mode: visitors see a maintenance page until the cutover finishes or is aborted.',
                default => 'The old site is still live. Downtime has not started.',
            },
        ],
        MigrationStatus::CutOver => [
            'The site is running on the new server',
            'The old site is in maintenance mode and its background work is stopped. Send visitors to the new server now (see “Switch DNS” below); until then they see the old server\'s maintenance page.',
        ],
        MigrationStatus::RolledBack => [
            'Rolled back: the old site is live again',
            'The new site is in maintenance mode with its background work stopped. You can rehearse again or discard the migration.',
        ],
        MigrationStatus::Completed => [
            'Completed',
            'The site lives on the new server. The old site and its database were left in place, in maintenance mode: delete them in Forge when you no longer need them.',
        ],
        MigrationStatus::Discarded => [
            'Discarded',
            'What this migration created on the new server has been deleted. The old site was not changed.',
        ],
    };
@endphp

<flux:callout icon="information-circle" :color="$status->color()">
    <flux:callout.heading>{{ $heading }}</flux:callout.heading>
    <flux:callout.text>
        {{ $text }}
        @if ($status === MigrationStatus::Finalizing && $downAt)
            Downtime began {{ \Illuminate\Support\Carbon::parse($downAt)->diffForHumans() }}.
        @endif
    </flux:callout.text>
</flux:callout>
