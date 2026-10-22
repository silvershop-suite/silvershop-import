<?php

declare(strict_types=1);

namespace SilverShop\Import\Source;

use SilverShop\Import\Model\ImportProfile;

/**
 * The per-run context handed to a connector's {@link ImportSource::fetch()} and carried through the
 * engine: which profile and domain are running, whether this is a dry-run (stage + simulate, write
 * nothing), the delta cursor to fetch past, and what triggered the run. Immutable.
 */
final class ImportContext
{
    public const TRIGGER_MANUAL = 'manual';
    public const TRIGGER_CRON = 'cron';
    public const TRIGGER_WEBHOOK = 'webhook';

    /**
     * @param ImportProfile $profile     the configured profile driving this run
     * @param string        $domain      the domain being synced (one of {@link \SilverShop\Import\Support\Domain})
     * @param bool          $dryRun      true = stage + simulate apply only; no product is written
     * @param string|null   $since       the delta cursor: fetch only records changed after this, or null for a full pull
     * @param string        $triggeredBy TRIGGER_* — recorded on the run for the audit trail
     */
    public function __construct(
        public readonly ImportProfile $profile,
        public readonly string $domain,
        public readonly bool $dryRun = false,
        public readonly ?string $since = null,
        public readonly string $triggeredBy = self::TRIGGER_MANUAL,
    ) {
    }

    /**
     * A full (non-delta) pull has no `since` cursor — the signal the engine uses to gate
     * deactivate/delete-missing (never retire records off a partial feed).
     */
    public function isFullPull(): bool
    {
        return $this->since === null || $this->since === '';
    }
}
