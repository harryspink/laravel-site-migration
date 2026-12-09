<?php

namespace App\Migration;

use App\Enums\RunType;
use App\Migration\Steps as S;

/**
 * The ordered steps of each kind of run.
 *
 * The order is the design. In particular: nothing that processes work
 * (scheduler, Horizon, cron entries, worker processes, push-to-deploy) is
 * switched on for the new site outside goLive(), and goLive() only appears
 * in the final pipeline, after the old site is confirmed down and its data
 * confirmed unchanged.
 */
class Pipelines
{
    /** @return array<int, class-string<Step>> */
    public static function for(RunType $type): array
    {
        return match ($type) {
            RunType::Rehearsal => self::rehearsal(),
            RunType::Final => self::final(),
            RunType::Abort => self::abort(),
            RunType::Rollback => self::rollback(),
            RunType::Certificates => [S\IssueCertificates::class],
            RunType::Complete => [S\DisarmSource::class, S\CopyHealthcheck::class],
            RunType::Discard => [S\DeleteTargetResources::class],
        };
    }

    /** No downtime. The old site is only read. */
    public static function rehearsal(): array
    {
        return [
            // The site may have changed since the wizard read it, or since the last rehearsal.
            S\RefreshSnapshot::class,
            S\InstallSshKeys::class,
            S\VerifySource::class,
            S\CheckTargetRedis::class,
            S\CreateTargetDatabase::class,
            S\CreateTargetSite::class,
            // Straight away, in case Forge switches anything on for a new site by itself:
            // nothing may run before the site holds the production .env and data.
            S\MakeTargetDormant::class,
            S\InstallTargetSiteUserKey::class,
            S\AddAliasDomains::class,
            S\WriteEnvironment::class,
            S\CopySiteSettings::class,
            S\PutTargetInMaintenance::class,
            // Before the first deploy, so migrations find the real tables.
            S\ImportTrialDatabase::class,
            S\WriteDeploymentScript::class,
            S\DeployTarget::class,
            S\CopyExtraFiles::class,
            S\EnableServingIntegrations::class,
            // Again: enabling an integration appends its own lines to the script.
            S\WriteDeploymentScript::class,
            S\ReopenTarget::class,
            S\CloneCertificates::class,
            S\MakeTargetDormant::class,
            S\SmokeTestTarget::class,
        ];
    }

    public static function final(): array
    {
        return [
            // Before the downtime window: the old site is still live.
            S\RefreshSnapshot::class,
            S\CheckCutoverReadiness::class,
            S\InstallSshKeys::class,
            S\WriteEnvironment::class,
            S\WriteDeploymentScript::class,
            S\DeployTarget::class,
            S\CheckCommitsMatch::class,
            S\MakeTargetDormant::class,
            S\PutTargetInMaintenance::class,

            // The window: the old site is down from here on.
            S\TakeSourceDown::class,
            S\WaitForSourceToSettle::class,
            S\DrainSourceQueues::class,
            S\StopSourceProcesses::class,
            S\RemoveSourceCronEntries::class,
            S\FingerprintSource::class,
            S\ImportFinalDatabase::class,
            S\PurgeTargetRedis::class,
            S\PrepareTargetApp::class,
            S\BringTargetUp::class,
            S\SmokeTestTarget::class,
            ...self::goLive(),
        ];
    }

    /** The only place the new site is allowed to start doing work. */
    public static function goLive(): array
    {
        return [
            S\StartTargetProcesses::class,
            S\EnableTargetScheduler::class,
            S\CreateTargetCronEntries::class,
            S\EnableTargetDeployHooks::class,
            S\WriteDeploymentScript::class,
        ];
    }

    /** From anywhere in the window before go-live: put the old site back. */
    public static function abort(): array
    {
        return [
            S\RestoreSource::class,
            S\ReopenTarget::class,
        ];
    }

    /** After go-live: stop the new site, keep a copy of its data, put the old site back. */
    public static function rollback(): array
    {
        return [
            S\StopTargetGoLive::class,
            S\WaitForTargetToSettle::class,
            S\PutTargetInMaintenance::class,
            S\DumpTargetDatabase::class,
            S\RestoreSource::class,
        ];
    }
}
