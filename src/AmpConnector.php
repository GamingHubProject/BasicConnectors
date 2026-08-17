<?php

namespace GamingHub\BasicConnectors;

use App\Connectors\ConnectorContract;
use App\Models\ConnectorInstance;
use RuntimeException;

/**
 * Stub only — not wired into connector.json (which currently registers one
 * connector class per package; see the package README) and not verified
 * against a real AMP panel, since none was available to test against when
 * this package was built. fetch() throws deliberately rather than
 * returning fabricated data, so a misconfigured admin sees a clear error
 * instead of silently-wrong server stats.
 */
class AmpConnector implements ConnectorContract
{
    public static function type(): string
    {
        return 'amp';
    }

    public function fetch(ConnectorInstance $instance, array $callConfig): array
    {
        throw new RuntimeException('The AMP connector is not yet implemented.');
    }
}
