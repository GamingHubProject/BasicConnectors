<?php

namespace GamingHub\BasicConnectors;

use GamingHub\Core\Capabilities\CapabilityValue;
use GamingHub\Core\Contracts\NormalizerContract;

/**
 * Parses PelicanConnector::fetch()'s merged payload — {"resources": <GET
 * .../resources>, "details": <GET .../{id}>, "allocations": <GET
 * .../network/allocations>} — into the "server-status" capability shape.
 *
 * Real /resources shape: {"object":"stats","attributes":{"current_state":
 * "running","is_suspended":false,"resources":{"memory_bytes":123,
 * "cpu_absolute":4.5,"disk_bytes":456,"network_rx_bytes":0,
 * "network_tx_bytes":0,"uptime":12345}}}
 *
 * Real /details shape (confirmed against pelican-dev/panel's own
 * ServerTransformer): {"object":"server","attributes":{"node":"node-1",
 * "status":"running"|null,"is_node_under_maintenance":false,
 * "is_transferring":false,"limits":{"memory":2048,"disk":10240,"cpu":200,
 * ...},"feature_limits":{"databases":0,"allocations":1,"backups":2},...}}.
 * 'status' is Pelican's own ServerState enum — installing/install_failed/
 * reinstall_failed/suspended/restoring_backup — and is null in the normal
 * running-or-stopped case (confirmed against Server::$casts and
 * Server::condition(), which is literally `$this->status ??
 * $this->retrieveStatus()`, the same fallback this normalizer already
 * used before this precedence chain existed). limits.memory/limits.disk
 * are megabytes — a different unit than resources.memory_bytes/disk_bytes
 * (bytes) — so current/limit needs a unit conversion before it means
 * anything. limits.cpu is already a percent-of-one-core value like
 * cpu_absolute (100 = 1 core), matching Pterodactyl-lineage convention, so
 * cpu needs no conversion, only the ratio. A limit of 0 is that same
 * lineage's "unlimited" — no meaningful percentage to compute against it,
 * so percent is left null rather than dividing by zero.
 *
 * Real /network/allocations shape: {"object":"list","data":[{"object":
 * "allocation","attributes":{"id":1,"ip":"1.2.3.4","ip_alias":null,
 * "port":25565,"notes":null,"is_default":true}}]}.
 *
 * 'cpu_percent'/'memory_bytes' are kept as pre-existing capability data
 * keys (current usage, not a ratio) so ServerFieldMapper's legacy mapping
 * to cpu_usage_percent/memory_usage_bytes keeps working unchanged; the new
 * percent-of-limit ratios get their own '*_percent_of_limit' keys so the
 * two different meanings never collide under the same name.
 *
 * Deliberately never carries 'invocation' (the rendered startup command,
 * present in the real /details response) into this output — it can embed
 * a hidden egg variable's actual value inline even though Pelican's own
 * Client API refuses to ever serialize that variable directly (see
 * EggVariableTransformer, which throws on a non-user_viewable variable).
 * This normalizer's output is the sanitized contract: only fields
 * explicitly pulled in here ever reach a Server column or, eventually, any
 * public-facing surface. The unsanitized raw payload this method receives
 * is a separate concern, persisted (if at all) by the caller, never by
 * this class.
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
        $featureLimits = $detailsAttrs['feature_limits'] ?? [];

        $cpuCurrent = $resources['cpu_absolute'] ?? null;
        $cpuLimit = $limits['cpu'] ?? null;

        $memoryCurrent = $resources['memory_bytes'] ?? null;
        $memoryLimit = isset($limits['memory']) ? $limits['memory'] * 1024 * 1024 : null;

        $diskCurrent = $resources['disk_bytes'] ?? null;
        $diskLimit = isset($limits['disk']) ? $limits['disk'] * 1024 * 1024 : null;

        return CapabilityValue::ok($this->capability(), [
            'online' => $resourcesAttrs['current_state'] === 'running',
            'server_status' => $this->resolveServerStatus($resourcesAttrs, $detailsAttrs),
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
            'supported_features' => [
                'resources' => true,
                'console' => true,
                'files' => true,
                'power_control' => true,
                'variables' => true,
                'schedules' => true,
                'allocations' => true,
                'backups' => ($featureLimits['backups'] ?? 0) > 0,
                'databases' => ($featureLimits['databases'] ?? 0) > 0,
            ],
            'allocations' => $this->parseAllocations($raw['allocations'] ?? []),
        ]);
    }

    /**
     * Mirrors the real precedence pelican-dev/panel itself uses in
     * Server::isInConflictState() — suspended, then node maintenance, then
     * not-yet-installed states, then restoring a backup, then an in-flight
     * transfer, all of which take priority over the live container state,
     * which is the fallback (matching Server::condition()'s own
     * `$this->status ?? $this->retrieveStatus()`). 'transferring' and
     * 'node_maintenance' aren't real ServerState/ContainerStatus string
     * values in Pelican — they're separate booleans there — collapsed
     * into this one unified string here because that's what a status
     * badge needs to show.
     */
    protected function resolveServerStatus(array $resourcesAttrs, array $detailsAttrs): string
    {
        $status = $detailsAttrs['status'] ?? null;

        return match (true) {
            $status === 'suspended' => 'suspended',
            ($detailsAttrs['is_node_under_maintenance'] ?? false) === true => 'node_maintenance',
            in_array($status, ['installing', 'install_failed', 'reinstall_failed'], true) => $status,
            $status === 'restoring_backup' => 'restoring_backup',
            ($detailsAttrs['is_transferring'] ?? false) === true => 'transferring',
            default => $resourcesAttrs['current_state'],
        };
    }

    /**
     * @return array<int, array{external_id: ?int, ip: string, ip_alias: ?string, port: ?int, is_default: bool, notes: ?string}>
     */
    protected function parseAllocations(array $allocationsResponse): array
    {
        return collect($allocationsResponse['data'] ?? [])
            ->map(fn (array $entry) => [
                'external_id' => $entry['attributes']['id'] ?? null,
                'ip' => $entry['attributes']['ip'] ?? '',
                'ip_alias' => $entry['attributes']['ip_alias'] ?? null,
                'port' => $entry['attributes']['port'] ?? null,
                'is_default' => (bool) ($entry['attributes']['is_default'] ?? false),
                'notes' => $entry['attributes']['notes'] ?? null,
            ])
            ->filter(fn (array $allocation) => $allocation['ip'] !== '')
            ->values()
            ->all();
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
