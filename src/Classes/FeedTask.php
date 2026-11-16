<?php

namespace Dashed\DashedEcommerceChannable\Classes;

use Throwable;
use Dashed\DashedCore\Models\BackgroundTask;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Meldt het vernieuwen van de feed in het takenicoon van dashed-core. Een
 * vernieuwing vanaf de instellingenpagina krijgt een eigen taak van de
 * beheerder; de geplande en automatische rondes delen één regel per dag,
 * anders loopt het takenmenu vol.
 *
 * Alles hier is bijzaak: een oudere dashed-core kent het model niet en een
 * fout in de administratie mag de feed nooit tegenhouden.
 */
class FeedTask
{
    public const TYPE = 'channable-feed';

    public const TYPE_SCHEDULED = 'channable-feed-scheduled';

    /** Of de balk van de lopende job de feedregels telt (en niet de productgroepen). */
    private static bool $countsRows = true;

    /**
     * Gestart vanaf de instellingenpagina. Met productgroepen telt de taak
     * eerst die groepen af; de feed zelf volgt daarna.
     */
    public static function start(?Authenticatable $user, int $groupsTotal = 0): void
    {
        if (! self::available()) {
            return;
        }

        BackgroundTask::begin(
            self::TYPE,
            $groupsTotal > 0 ? __('Channable-feed vernieuwen met producten') : __('Channable-feed vernieuwen'),
            $groupsTotal > 0 ? $groupsTotal : null,
            $user,
        );
    }

    public static function groupsDone(): void
    {
        if (! self::available()) {
            return;
        }

        rescue(function () {
            $done = (int) (FeedProgress::get()['groups_done'] ?? 0);
            self::active()?->progress($done);
        }, report: false);
    }

    /**
     * De taak waar een feedjob in meldt: die van de beheerder als de job een
     * vernieuwing vanaf de instellingenpagina uitvoert, anders de regel van
     * vandaag.
     */
    public static function forJob(bool $tracked, int $rows): ?BackgroundTask
    {
        if (! self::available()) {
            return null;
        }

        return rescue(function () use ($tracked, $rows) {
            // $tracked is ook waar voor een nieuwe poging van de job die de
            // vernieuwing had overgenomen (FeedProgress::ownedBy()). Een
            // gewone ronde die toevallig tegelijk loopt krijgt de regel van
            // vandaag en sluit de taak van de beheerder dus niet af.
            $task = $tracked ? self::active() : null;

            self::$countsRows = true;

            if ($task) {
                // Zonder productgroepen telt de balk de feedregels.
                if ($task->total) {
                    self::$countsRows = false;

                    return $task;
                }

                return $task->progress(0, $rows ?: null);
            }

            return DailyTask::start(self::TYPE_SCHEDULED, __('Channable-feed bijwerken'), $rows);
        }, null, report: false);
    }

    public static function advance(?BackgroundTask $task, int $rows): void
    {
        // Met productgroepen als totaal blijft de balk op die telling staan.
        if (self::$countsRows) {
            $task?->advance($rows);
        }
    }

    /**
     * Na de laatste poging van een feedjob. $owned zegt of de job de
     * vernieuwing van de beheerder had overgenomen (FeedProgress::ownedBy());
     * dan is die taak mislukt, anders de regel van vandaag.
     */
    public static function fail(Throwable $e, bool $owned): void
    {
        if (! self::available()) {
            return;
        }

        rescue(function () use ($e, $owned) {
            $owned
                ? self::active()?->fail($e)
                : DailyTask::fail(self::TYPE_SCHEDULED, $e);
        }, report: false);
    }

    private static function active(): ?BackgroundTask
    {
        return BackgroundTask::query()
            ->where('type', self::TYPE)
            ->active()
            ->latest('id')
            ->first();
    }

    private static function available(): bool
    {
        return class_exists(BackgroundTask::class);
    }
}
