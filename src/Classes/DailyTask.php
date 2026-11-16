<?php

namespace Dashed\DashedEcommerceChannable\Classes;

use Throwable;
use Dashed\DashedCore\Models\BackgroundTask;

/**
 * Een geplande of automatische ronde in het takenicoon van dashed-core: één
 * regel per soort per dag, die elke ronde opnieuw op "Bezig" gaat. Een ronde
 * die elk kwartier draait zou anders het takenmenu volschrijven.
 *
 * Zonder beheerder (dus voor iedereen zichtbaar) en zonder melding in de bel.
 * Een oudere dashed-core kent het model niet, en een fout in de
 * administratie mag de ronde zelf nooit tegenhouden: alles hier geeft dan
 * null terug.
 */
class DailyTask
{
    public static function start(string $type, string $label, ?int $total = null): ?BackgroundTask
    {
        if (! self::available()) {
            return null;
        }

        return rescue(function () use ($type, $label, $total) {
            $task = BackgroundTask::query()->firstOrNew([
                'subject_type' => $type,
                'subject_id' => now()->toDateString(),
            ]);

            $task->fill([
                'type' => $type,
                'label' => $label,
                'user_id' => null,
                'status' => BackgroundTask::STATUS_RUNNING,
                'done' => 0,
                'total' => $total ?: null,
                'notify' => false,
                'message' => null,
                'result_url' => null,
                'result_label' => null,
                'started_at' => now(),
                'finished_at' => null,
            ])->save();

            return $task;
        }, null, report: false);
    }

    /**
     * Zet de lopende regel(s) van deze soort op mislukt, voor een job die na
     * zijn laatste poging in failed() terechtkomt.
     */
    public static function fail(string $type, Throwable|string $error): void
    {
        if (! self::available()) {
            return;
        }

        rescue(fn () => BackgroundTask::query()
            ->where('type', $type)
            ->active()
            ->get()
            ->each(fn (BackgroundTask $task) => $task->fail($error)), report: false);
    }

    public static function available(): bool
    {
        return class_exists(BackgroundTask::class);
    }
}
