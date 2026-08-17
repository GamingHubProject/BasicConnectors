<?php

namespace GamingHub\BasicConnectors;

use GamingHub\Core\Capabilities\CapabilityValue;
use GamingHub\Core\Contracts\NormalizerContract;

/**
 * Parses PelicanConnector::fetch()'s merged payload — {"resources": <GET
 * /api/client/servers/{id}/resources>, "details": <GET
 * /api/client/servers/{id}>} — into the "server-status" capability shape.
 *
 * Real /resources shape: {"object":"stats","attributes":{"current_state":
 * "running","is_suspended":false,"resources":{"memory_bytes":123,
 * "cpu_absolute":4.5,"disk_bytes":456,"network_rx_bytes":0,
 * "network_tx_bytes":0,"uptime":12345}}}
 *
 * Real /details shape (confirmed against pelican-dev/panel's own
 * ServerTransformer): {"object":"server","attributes":{"node":"node-1",
 * "status":"running","limits":{"memory":2048,"disk":10240,"cpu":200,...},
 * ...}}. limits.memory/limits.disk are megabytes — a different unit than
 * resources.memory_bytes/disk_bytes (bytes) — so current/limit needs a
 * unit conversion before it means anything. limits.cpu is already a
 * percent-of-one-core value like cpu_absolute (100 = 1 core), matching
 * Pterodactyl-lineage convention, so cpu needs no conversion, only the
 * ratio. A limit of 0 is that same lineage's "unlimited" — no meaningful
 * percentage to compute against it, so percent is left null rather than
 * dividing by zero or reporting something nonsensical.
 *
 * 'cpu_percent'/'memory_bytes' are kept as pre-existing capability data
 * keys (current usage, not a ratio) so ServerFieldMapper's legacy mapping
 * to cpu_usage_percent/memory_usage_bytes keeps working unchanged; the new
 * percent-of-limit ratios get their own '*_percent_of_limit' keys so the
 * two different meanings never collide under the same name.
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
        $resourcesAttrs = $raw['resources']['attributes'] ?? null;

        if (! is_array($resourcesAttrs) || ! isset($resourcesAttrs['current_state'])) {
            return CapabilityValue::unavailable($this->capability());
        }

        $resources = $resourcesAttrs['resources'] ?? [];
        $detailsAttrs = $raw['details']['attributes'] ?? [];
        $limits = $detailsAttrs['limits'] ?? [];

        $cpuCurrent = $resources['cpu_absolute'] ?? null;
        $cpuLimit = $limits['cpu'] ?? null;

        $memoryCurrent = $resources['memory_bytes'] ?? null;
        $memoryLimit = isset($limits['memory']) ? $limits['memory'] * 1024 * 1024 : null;

        $diskCurrent = $resources['disk_bytes'] ?? null;
        $diskLimit = isset($limits['disk']) ? $limits['disk'] * 1024 * 1024 : null;

        return CapabilityValue::ok($this->capability(), [
            'online' => $resourcesAttrs['current_state'] === 'running',
            'server_status' => $detailsAttrs['status'] ?? $resourcesAttrs['current_state'],
            'node_name' => $detailsAttrs['node'] ?? null,
            'uptime' => $resources['uptime'] ?? null,
            'memory_bytes' => $memoryCurrent,
            'cpu_percent' => $cpuCurrent,
            'cpu_current' => $cpuCurrent,
            'cpu_limit' => $cpuLimit ?: null,
            'cpu_percent_of_limit' => $this->percentOfLimit($cpuCurrent, $cpuLimit),
            'memory_current' => $memoryCurrent,
            'memory_limit' => $memoryLimit,
            'memory_percent_of_limit' => $this->percentOfLimit($memoryCurrent, $memoryLimit),
            'disk_current' => $diskCurrent,
            'disk_limit' => $diskLimit,
            'disk_percent_of_limit' => $this->percentOfLimit($diskCurrent, $diskLimit),
            'network_rx' => $resources['network_rx_bytes'] ?? null,
            'network_tx' => $resources['network_tx_bytes'] ?? null,
        ]);
    }

    protected function percentOfLimit(?float $current, ?float $limit): ?float
    {
        if ($current === null || $limit === null || $limit <= 0) {
            return null;
        }

        return round(($current / $limit) * 100, 2);
    }

    public function capability(array $config = []): string
    {
        return 'server-status';
    }
}
