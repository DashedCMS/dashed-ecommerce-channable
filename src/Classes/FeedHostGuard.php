<?php

namespace Dashed\DashedEcommerceChannable\Classes;

use RuntimeException;

/**
 * Houdt een feed met links naar een andere omgeving buiten de bucket.
 *
 * De feedjob schrijft naar de `dashed`-disk, en lokaal is dat dezelfde bucket als
 * op productie. Een lokale run schreef zo ooit 1143 links met https://lovora.test
 * in de live feed, waarna Google Merchant Center al die producten afkeurde.
 * Daarom schrijft de job niets als de site-URL een lokale omgeving is of als een
 * link bij een andere host hoort dan de site-URL.
 */
class FeedHostGuard
{
    /** Eindes van hostnamen die nooit een echte winkel zijn. */
    private const LOCAL_SUFFIXES = ['.test', '.local', '.localhost', '.example', '.invalid', '.internal'];

    /** Een link zonder host (leeg of relatief), geteld tijdens het controleren. */
    private int $withoutHost = 0;

    private readonly string $expectedHost;

    /** @var list<string> */
    private readonly array $allowedHosts;

    public function __construct(?string $appUrl = null, ?array $allowedHosts = null)
    {
        $appUrl ??= (string) config('app.url');
        // Een domein uit dashed__site_domains (lovoraliving.de bij Lovora) hoort bij deze installatie.
        $allowedHosts = array_merge(
            $allowedHosts ?? (array) config('dashed-ecommerce-channable.allowed_feed_hosts', []),
            self::siteDomainHosts()
        );

        $this->expectedHost = self::normalizeHost((string) parse_url($appUrl, PHP_URL_HOST));
        $this->allowedHosts = array_values(array_filter(array_map(
            fn ($host) => self::normalizeHost((string) $host),
            $allowedHosts
        )));

        $this->assertSiteUrlIsProduction($appUrl);
    }

    /** @return list<string> */
    private static function siteDomainHosts(): array
    {
        if (! class_exists(\Dashed\DashedCore\Classes\SiteDomains::class)) {
            return [];
        }

        try {
            return array_values(array_map('strval', array_keys(\Dashed\DashedCore\Classes\SiteDomains::all())));
        } catch (\Throwable) {
            return [];
        }
    }

    public static function fromConfig(): self
    {
        return new self();
    }

    public static function isLocalHost(string $host): bool
    {
        $host = self::normalizeHost($host);

        if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gooit een uitzondering als de payload van één feedregel naar een andere host linkt.
     * Een regel zonder link of met een relatieve link telt mee in withoutHost(): Google
     * keurt die zelf af, en één lege regel is geen reden om de hele feed te laten staan.
     */
    public function assertPayload(string $payload, int|string|null $productId = null, ?string $locale = null): void
    {
        $data = json_decode($payload, true);
        $data = is_array($data) ? $data : [];
        $productId ??= $data['id'] ?? null;
        $link = trim((string) ($data['link'] ?? ''));
        $host = $link === '' ? '' : self::normalizeHost((string) parse_url($link, PHP_URL_HOST));

        if ($host === '') {
            $this->withoutHost++;

            return;
        }

        // Heeft de taal een eigen domein (lovoraliving.de voor het Duits), dan hoort de link daar en
        // nergens anders. Anders zou een Nederlandse link naar het Duitse domein, of andersom, het
        // alarm van deze guard omzeilen.
        $localeHost = $locale ? $this->hostForLocale($locale) : null;

        if ($localeHost !== null) {
            if ($host === $localeHost || in_array($host, self::configuredHosts(), true)) {
                return;
            }

            throw new RuntimeException(sprintf(
                'Feed niet geschreven: product %s (taal %s) linkt naar %s, terwijl die taal op %s hoort (%s). '
                . 'Draai de feed alleen vanaf de omgeving waar de links bij horen.',
                $productId ?? '?',
                $locale,
                $host,
                $localeHost,
                $link
            ));
        }

        if ($host === $this->expectedHost || in_array($host, $this->allowedHosts, true)) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Feed niet geschreven: product %s linkt naar %s, terwijl de site %s is (%s). '
            . 'Draai de feed alleen vanaf de omgeving waar de links bij horen.',
            $productId ?? '?',
            $host,
            $this->expectedHost,
            $link
        ));
    }

    /** Het domein van een taal van deze site, of null als die taal geen eigen domein heeft. */
    private function hostForLocale(string $locale): ?string
    {
        if (! class_exists(\Dashed\DashedCore\Classes\SiteDomains::class)) {
            return null;
        }

        try {
            $rows = collect(\Dashed\DashedCore\Classes\SiteDomains::all());
            $own = $rows->first(fn ($row) => self::normalizeHost((string) $row['host']) === $this->expectedHost);
            $row = $own
                ? $rows->where('site_id', $own['site_id'])->where('locale', $locale)->sortByDesc('is_primary')->first()
                : null;

            return $row ? self::normalizeHost((string) $row['host']) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private static function configuredHosts(): array
    {
        return array_values(array_filter(array_map(
            fn ($host) => self::normalizeHost((string) $host),
            (array) config('dashed-ecommerce-channable.allowed_feed_hosts', [])
        )));
    }

    /** Aantal regels zonder (bruikbare) link tot nu toe. */
    public function withoutHost(): int
    {
        return $this->withoutHost;
    }

    private function assertSiteUrlIsProduction(string $appUrl): void
    {
        if (self::isLocalHost($this->expectedHost)) {
            throw new RuntimeException(sprintf(
                'Feed niet geschreven: app.url is "%s", een lokale omgeving. De dashed-disk is lokaal dezelfde bucket als op productie.',
                $appUrl
            ));
        }
    }

    private static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
