@php
    use App\Enums\RunStatus;
    use App\Enums\StepStatus;

    $steps = $run->steps;
    $settled = $steps->filter(fn ($step) => $step->status->isSettled())->count();

    // Only the newest run can be continued, and only while it is failed or paused.
    $resumable = in_array($run->status, [RunStatus::Failed, RunStatus::Waiting], true) && $run->id === $this->history->first()?->id;

    $runLabel = match ($run->status) {
        RunStatus::Pending => 'queued',
        RunStatus::Running => 'running',
        RunStatus::Waiting => 'needs you',
        RunStatus::Succeeded => 'finished',
        RunStatus::Failed => 'stopped',
        RunStatus::Cancelled => 'closed',
    };
@endphp

<div class="rounded-xl border border-zinc-200 dark:border-zinc-700" wire:key="run-{{ $run->id }}">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <flux:heading size="lg">{{ $run->type->label() }}</flux:heading>
                <flux:badge size="sm" :color="$run->status->color()">{{ $runLabel }}</flux:badge>
            </div>
            <flux:text>
                Started {{ $run->created_at->diffForHumans() }}{{ $run->user ? ' by '.$run->user->name : '' }}
                · {{ $settled }} of {{ $steps->count() }} steps done
            </flux:text>
        </div>

        @if ($run->status->isActive())
            <flux:button size="sm" icon="stop" wire:click="stop" wire:confirm="Stop this run once the step it is on has finished? You can continue it afterwards.">
                Stop after this step
            </flux:button>
        @endif
    </div>

    @if ($run->status === RunStatus::Pending && $run->created_at->lt(now()->subSeconds(45)))
        <div class="border-b border-zinc-200 px-5 py-3 dark:border-zinc-700">
            <flux:text>
                Still queued. Runs are carried out by the tool's queue worker; if it is not running, or is busy with another migration, nothing happens here.
                <flux:link :href="route('system')" wire:navigate>See the System page</flux:link>
            </flux:text>
        </div>
    @endif

    <ol class="divide-y divide-zinc-100 dark:divide-zinc-700/60">
        @foreach ($steps as $step)
            @php
                $needsPerson = in_array($step->status, [StepStatus::Failed, StepStatus::Waiting], true);
                $expanded = $needsPerson || $step->status === StepStatus::Running;
                $acknowledgeable = str_starts_with((string) $step->error, '[ack] ');
                $message = $acknowledgeable ? substr((string) $step->error, 6) : $step->error;
                $seconds = $step->started_at && $step->finished_at ? (int) abs($step->started_at->diffInSeconds($step->finished_at)) : null;
            @endphp

            {{-- Keyed by status too, so a step opens by itself when it starts or stops. --}}
            <li wire:key="step-{{ $step->id }}-{{ $step->status->value }}" x-data="{ open: @js($expanded) }" class="px-5 py-3">
                <button type="button" class="flex w-full items-center gap-3 text-start" x-on:click="open = ! open">
                    <span class="flex size-5 shrink-0 items-center justify-center">
                        @switch($step->status)
                            @case(StepStatus::Running)
                                <flux:icon.loading class="size-5 text-amber-500" />
                                @break
                            @case(StepStatus::Waiting)
                                <flux:icon.pause-circle variant="mini" class="text-sky-500" />
                                @break
                            @case(StepStatus::Done)
                                <flux:icon.check-circle variant="mini" class="text-green-500" />
                                @break
                            @case(StepStatus::Failed)
                                <flux:icon.x-circle variant="mini" class="text-red-500" />
                                @break
                            @case(StepStatus::Skipped)
                                <flux:icon.minus-circle variant="mini" class="text-zinc-400" />
                                @break
                            @default
                                <span class="size-3.5 rounded-full border-2 border-zinc-300 dark:border-zinc-600"></span>
                        @endswitch
                    </span>

                    <span @class([
                        'flex-1 text-sm',
                        'font-medium text-zinc-800 dark:text-white' => $step->status !== StepStatus::Pending && $step->status !== StepStatus::Skipped,
                        'text-zinc-500 dark:text-zinc-400' => $step->status === StepStatus::Pending || $step->status === StepStatus::Skipped,
                    ])>
                        {{ $step->label }}
                        @if ($step->status === StepStatus::Skipped)
                            <span class="text-zinc-400">— skipped</span>
                        @endif
                    </span>

                    @if ($seconds !== null)
                        <span class="text-xs tabular-nums text-zinc-400">{{ $seconds >= 90 ? round($seconds / 60).' min' : $seconds.'s' }}</span>
                    @endif

                    <flux:icon.chevron-down variant="micro" class="text-zinc-400 transition-transform" x-bind:class="open ? 'rotate-180' : ''" />
                </button>

                <div x-show="open" @if (! $expanded) style="display: none" @endif class="mt-3 space-y-3 ps-8">
                    @if ($message && $needsPerson)
                        <flux:callout :variant="$step->status === StepStatus::Failed ? 'danger' : null" :color="$step->status === StepStatus::Waiting ? 'sky' : null" :icon="$step->status === StepStatus::Failed ? 'x-circle' : 'pause-circle'">
                            <flux:callout.heading>{{ $step->status === StepStatus::Failed ? 'This step failed' : 'This step is waiting for you' }}</flux:callout.heading>
                            <flux:callout.text><span class="whitespace-pre-wrap break-words">{{ $message }}</span></flux:callout.text>

                            @if ($resumable)
                                <x-slot name="actions">
                                    @if ($step->status === StepStatus::Failed)
                                        <flux:button size="sm" variant="primary" icon="arrow-path" wire:click="retry">Retry this step</flux:button>
                                    @else
                                        <flux:button size="sm" variant="primary" icon="arrow-path" wire:click="retry">Check again</flux:button>
                                        @if ($acknowledgeable)
                                            <flux:button size="sm" icon="forward" wire:click="proceed">Continue</flux:button>
                                        @endif
                                    @endif
                                </x-slot>
                            @endif
                        </flux:callout>
                    @elseif ($message)
                        <flux:text class="whitespace-pre-wrap break-words">{{ $message }}</flux:text>
                    @endif

                    @if (filled($step->log))
                        <pre class="max-h-96 overflow-auto rounded-lg bg-zinc-50 p-3 text-xs leading-relaxed whitespace-pre-wrap break-words text-zinc-700 dark:bg-zinc-900 dark:text-zinc-300">{{ $step->log }}</pre>
                    @elseif (! $message)
                        <flux:text>{{ $step->status === StepStatus::Pending ? 'Not started yet.' : 'Nothing was logged.' }}</flux:text>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>
</div>
