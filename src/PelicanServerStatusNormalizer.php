<?php

namespace GamingHub\BasicConnectors;

use GamingHub\Core\Capabilities\CapabilityValue;
use GamingHub\Core\Contracts\NormalizerContract;

/**
 * Parses Pelican's Client API — GET /api/client/servers/{id}/resources —
 * into the "server-status" capability shape. Real response shape:
 * {"object":"stats","attributes":{"current_state":"running","is_suspended":false,
 *  "resources":{"memory_bytes":123,"cpu_absolute":4.5,"disk_bytes":456,
 *  "network_rx_bytes":0,"network_tx_bytes":0,"uptime":12345}}}
 *
 * Game-agnostic: Pelican reports process-level stats regardless of which
 * game runs on the server, so this normalizer isn't game-specific — only
 * Pelican-specific, which is exactly why it travels with PelicanConnector
 * in this package rather than living in Core: Core's own normalizers
 * (GamingHub\Core\Normalizers\*) are the generic, always-available ones,
 * and this one is neither.
 */
class PelicanServerStatusNormalizer implements NormalizerContract
{
    public function normalize(array $raw, array $config = []): CapabilityValue
    {
        $attributes = $raw['attributes'] ?? null;

        if (! is_array($attributes) || ! isset($attributes['current_state'])) {
            return CapabilityValue::unavailable($this->capability());
        }

        $resources = $attributes['resources'] ?? [];

        return CapabilityValue::ok($this->capability(), [
            'online' => $attributes['current_state'] === 'running',
            'memory_bytes' => $resources['memory_bytes'] ?? null,
            'cpu_percent' => $resources['cpu_absolute'] ?? null,
            'uptime' => $resources['uptime'] ?? null,
        ]);
    }

    public function capability(array $config = []): string
    {
        return 'server-status';
    }
}
