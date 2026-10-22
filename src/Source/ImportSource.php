<?php

declare(strict_types=1);

namespace SilverShop\Import\Source;

/**
 * The published contract a connector implements and registers so the engine can import from a system
 * without knowing anything system-specific — the import-side analogue of product-feed's
 * {@code ChannelFeed} and newsletter's {@code NewsletterProvider}. Shaped with capability flags +
 * {@see self::isConfigured()} so a source is inert until configured.
 *
 * The capability flags advertise what the SYSTEM can provide, not what a given profile chooses to sync.
 * Write-back ({@code push()}) is intentionally out of this v1 contract — it is the Phase-3 surface and
 * will be added as a separate optional capability so pull-only connectors stay simple.
 */
interface ImportSource
{
    /** Short, stable registry key, lower-case, no spaces (e.g. {@code "excel"}, {@code "k3"}). */
    public function getKey(): string;

    /** Human-readable name for CMS / CLI display (e.g. {@code "K3 kassa (SOAP)"}). */
    public function getName(): string;

    /** Whether the source is ready to use (env keys present, file available, …) — inert until true. */
    public function isConfigured(): bool;

    /** The system can provide product records. */
    public function supportsProducts(): bool;

    /** The system can provide stock levels. */
    public function supportsStock(): bool;

    /** The system can provide prices. */
    public function supportsPrices(): bool;

    /**
     * PHASE 1 (stage): yield the records for one domain as {@link SourceRecord}s. A generator, so a large
     * feed streams rather than buffering. A source that is unreachable should throw a
     * {@link \RuntimeException} — the engine soft-fails the run and keeps existing data.
     *
     * @return iterable<SourceRecord>
     */
    public function fetch(ImportContext $context): iterable;
}
