<?php

namespace Dashed\DashedEcommerceChannable\Jobs;

use RuntimeException;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\DB;
use Dashed\DashedCore\Classes\Sites;
use Illuminate\Support\Facades\Cache;
use Dashed\DashedCore\Classes\Locales;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Dashed\DashedCore\Models\BackgroundTask;
use Illuminate\Contracts\Filesystem\Filesystem;
use Dashed\DashedEcommerceChannable\Classes\FeedTask;
use Dashed\DashedEcommerceChannable\Classes\FeedProgress;
use Dashed\DashedEcommerceChannable\Classes\FeedHostGuard;
use Dashed\DashedEcommerceChannable\Classes\FeedExclusions;

class CreateJSONFeedsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const PENDING_KEY = 'dashed-channable-feed-pending';

    public const FINGERPRINT_KEY = 'dashed-channable-feed-fingerprint';

    public const DEBOUNCE_SECONDS = 60;

    public int $timeout = 6000;
    public int $tries = 10;

    /**
     * @param  bool  $force  Write the feeds even when no feed data changed since the last run.
     */
    public function __construct(public bool $force = false)
    {
    }

    /**
     * Collapses a burst of product updates into one feed rebuild a minute later.
     */
    public static function dispatchDebounced(): void
    {
        if (Cache::add(self::PENDING_KEY, true, self::DEBOUNCE_SECONDS * 5)) {
            static::dispatch()->onQueue('ecommerce')->delay(self::DEBOUNCE_SECONDS);
        }
    }

    public function handle(): void
    {
        // Updates from here on need a new run.
        Cache::forget(self::PENDING_KEY);

        // A retry of the job that took over a refresh from the settings page
        // keeps reporting into it; otherwise the progress bar would stand
        // still until it went stale.
        $jobId = $this->job?->uuid();
        $tracked = FeedProgress::claim($jobId) || ($jobId !== null && FeedProgress::ownedBy($jobId));
        $locales = collect(Locales::getLocales())->map(fn ($locale) => $locale['id'] ?? $locale)->values()->all();
        $fingerprint = $this->fingerprint($locales);

        if (! $this->force && ! $tracked && Cache::get(self::FINGERPRINT_KEY) === $fingerprint) {
            return;
        }

        if ($tracked) {
            FeedProgress::running($fingerprint['rows']);
        }

        $task = FeedTask::forJob($tracked, $fingerprint['rows']);

        try {
            // Voor het eerste woord naar de bucket: een lokale site-URL of een
            // link naar een andere host laat de job falen, zonder te schrijven.
            $guard = FeedHostGuard::fromConfig();

            $disk = Storage::disk('dashed');

            foreach ($locales as $localeId) {
                $this->writeLocale($disk, $localeId, $tracked, $task, $guard);
            }

            // Sites met eigen prijs, voorraad of zichtbaarheid krijgen een eigen
            // bestand, met de links van hun eigen domein.
            $own = $this->sitesWithOwnFeed();

            // Een site zonder afwijkingen krijgt het basisbestand weer.
            foreach (Sites::getSites() as $site) {
                if (! isset($own[(string) $site['id']])) {
                    foreach (Locales::getLocalesForSite((string) $site['id']) as $localeRow) {
                        $disk->delete("channable-feeds/channable-feed-{$site['id']}-{$localeRow['id']}.json");
                    }
                }
            }

            foreach ($own as $siteId => $siteLocales) {
                $siteGuard = new FeedHostGuard(Sites::rootUrl($siteId));

                foreach ($siteLocales as $localeId) {
                    $this->writeLocale($disk, $localeId, false, null, $siteGuard, $siteId);
                }
            }
        } catch (RuntimeException $exception) {
            // Een tweede poging geeft hetzelfde antwoord, dus niet tien keer proberen.
            // Zonder queue-job (channable:create-json-feeds draait sync) roept niemand
            // failed() aan; dan doen we dat zelf, en de uitzondering stopt het commando.
            if ($this->job) {
                $this->job->fail($exception);
            } else {
                $this->failed($exception);
            }

            throw $exception;
        }

        if ($guard->withoutHost() > 0) {
            logger()->warning('Channable-feed bevat regels zonder bruikbare link', ['aantal' => $guard->withoutHost()]);
        }

        Cache::forever(self::FINGERPRINT_KEY, $fingerprint);

        $task?->finish(__(':aantal regels geschreven.', ['aantal' => $fingerprint['rows']]));

        if ($tracked) {
            FeedProgress::done();
        }
    }

    /**
     * Builds the feed in a temporary file and uploads it in one go: appending
     * to an S3 object downloads and re-uploads the whole file every time.
     */
    private function writeLocale(Filesystem $disk, string $localeId, bool $tracked, ?BackgroundTask $task, FeedHostGuard $guard, ?string $siteId = null): void
    {
        $stream = fopen('php://temp/maxmemory:' . (8 * 1024 * 1024), 'w+b');
        fwrite($stream, '[');
        $first = true;

        $query = $this->feedRows([$localeId]);

        if ($siteId !== null) {
            // De regel van de site zelf waar die er is, anders de basisregel.
            $query->leftJoin('dashed__product_feed_data as site_feed', function ($join) use ($siteId) {
                $join->on('site_feed.product_id', '=', 'feed.product_id')
                    ->on('site_feed.locale', '=', 'feed.locale')
                    ->where('site_feed.site_id', '=', $siteId);
            })
                ->whereJsonContains('product.site_ids', $siteId)
                ->whereNotExists(function ($q) use ($siteId) {
                    $q->select(DB::raw(1))->from('dashed__product_site as ps')
                        ->whereColumn('ps.product_id', 'feed.product_id')
                        ->where('ps.site_id', $siteId)
                        ->where('ps.public', 0);
                });
        }

        $query->select('feed.product_id', DB::raw($siteId !== null ? 'COALESCE(site_feed.payload, feed.payload) as payload' : 'feed.payload'))
            ->chunkById(2000, function ($rows) use ($stream, &$first, $tracked, $task, $guard, $localeId) {
                foreach ($rows as $row) {
                    if (empty($row->payload)) {
                        continue;
                    }

                    $guard->assertPayload($row->payload, $row->product_id, $localeId);

                    fwrite($stream, $first ? $row->payload : ',' . $row->payload);
                    $first = false;
                }

                if ($tracked) {
                    FeedProgress::advance($rows->count());
                }

                FeedTask::advance($task, $rows->count());
            }, 'feed.product_id', 'product_id');

        fwrite($stream, ']');
        rewind($stream);

        $name = $siteId === null ? $localeId : "{$siteId}-{$localeId}";
        $disk->writeStream("channable-feeds/channable-feed-{$name}.json", $stream, [
            'ContentType' => 'application/json',
        ]);

        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    /**
     * Changes whenever a feed row is written, added or removed, or a product is deleted.
     */
    private function fingerprint(array $locales): array
    {
        $stats = $this->feedRows($locales)
            ->selectRaw('count(*) as row_count, max(feed.updated_at) as last_update, sum(feed.product_id) as product_sum')
            ->first();

        $siteStats = self::hasSiteColumn()
            ? DB::table('dashed__product_feed_data')->where('site_id', '!=', '')->selectRaw('count(*) as c, max(updated_at) as u')->first()
            : null;

        return [
            'sites' => $siteStats ? [(int) $siteStats->c, (string) $siteStats->u] : null,
            'locales' => $locales,
            'rows' => (int) $stats->row_count,
            'updated_at' => (string) $stats->last_update,
            'products' => (string) $stats->product_sum,
        ];
    }

    private function feedRows(array $locales)
    {
        $query = DB::table('dashed__product_feed_data as feed')
            ->join('dashed__products as product', 'product.id', '=', 'feed.product_id')
            ->whereNull('product.deleted_at')
            // A product that was hidden after its feed row was built keeps that row; it must not reach any channel.
            ->where('product.public', 1)
            ->whereIn('feed.locale', $locales);

        if (self::hasSiteColumn()) {
            $query->where('feed.site_id', '');
        }

        return FeedExclusions::apply($query, 'product.product_group_id');
    }

    private static function hasSiteColumn(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasColumn('dashed__product_feed_data', 'site_id');
    }

    /**
     * Sites waarvoor minstens één feedregel afwijkt (kolom site_id gevuld).
     *
     * @return array<string, list<string>> site => talen
     */
    private function sitesWithOwnFeed(): array
    {
        if (! self::hasSiteColumn()) {
            return [];
        }

        $siteIds = DB::table('dashed__product_feed_data')->where('site_id', '!=', '')->distinct()->pluck('site_id');
        $result = [];

        foreach ($siteIds as $siteId) {
            if (Sites::exists($siteId)) {
                $result[(string) $siteId] = collect(Locales::getLocalesForSite((string) $siteId))->pluck('id')->all();
            }
        }

        return $result;
    }

    public function failed(\Throwable $exception): void
    {
        logger()->error('CreateJSONFeedsJob failed', [
            'message' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);

        // Only the job that owns the refresh from the settings page may mark
        // it as failed; a parallel scheduled run failing says nothing about it.
        $owned = FeedProgress::ownedBy($this->job?->uuid());

        FeedTask::fail($exception, $owned);

        if ($owned) {
            FeedProgress::failed($exception->getMessage());
        }
    }
}
