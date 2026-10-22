<?php

declare(strict_types=1);

namespace SilverShop\Import\Registry;

use SilverShop\Import\Source\ImportSource;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;

/**
 * Registry of the installed import SOURCE TYPES. A connector declares its source in config (key =>
 * Injector service) so it plugs in without the core knowing about it — the exact analogue of
 * product-feed's {@code ChannelFeedRegistry} and newsletter's {@code NewsletterProviderRegistry}:
 *
 *   SilverShop\Import\Registry\ImportSourceRegistry:
 *     sources:
 *       excel: '%$SilverShop\Import\Excel\ExcelImportSource'
 *     enabled_sources:
 *       - excel
 *
 * Note the registry lists source TYPES; the configured INSTANCES are {@link \SilverShop\Import\Model\ImportProfile}
 * rows (many profiles may use one source). A source is keyed by its own {@link ImportSource::getKey()},
 * so a mis-keyed config entry can't shadow another source.
 */
class ImportSourceRegistry
{
    use Configurable;
    use Injectable;

    /**
     * @var array<string, string> source key => Injector service name / class.
     */
    private static array $sources = [];

    /**
     * @var array<int, string> keys of the sources a shop has turned on. Empty by default: a fresh install
     *      imports nothing until a connector is installed and its key enabled here.
     */
    private static array $enabled_sources = [];

    /**
     * Every registered source, keyed by its source key, in config order.
     *
     * @return array<string, ImportSource>
     */
    public function all(): array
    {
        $sources = [];
        foreach ((array) static::config()->get('sources') as $service) {
            if (!$service) {
                continue;
            }
            $source = Injector::inst()->get($service);
            if ($source instanceof ImportSource) {
                $sources[$source->getKey()] = $source;
            }
        }

        return $sources;
    }

    /**
     * One registered source by key, or null when the key is unknown.
     */
    public function get(string $key): ?ImportSource
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * Whether the source key is registered at all.
     */
    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * The enabled sources (registered AND listed in {@see self::$enabled_sources}), keyed by source key.
     *
     * @return array<string, ImportSource>
     */
    public function enabled(): array
    {
        $enabledKeys = array_values(array_unique(array_map(
            static fn ($key): string => (string) $key,
            (array) static::config()->get('enabled_sources')
        )));

        $all = $this->all();
        $enabled = [];
        foreach ($enabledKeys as $key) {
            if (isset($all[$key])) {
                $enabled[$key] = $all[$key];
            }
        }

        return $enabled;
    }

    /**
     * Whether a source is both registered and enabled.
     */
    public function isEnabled(string $key): bool
    {
        return isset($this->enabled()[$key]);
    }
}
