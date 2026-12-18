<?php

namespace App\Domain\Network;

use Carbon\CarbonImmutable;

/** Manual evidence is an indication; it neither establishes device state nor changes service. */
final class TopologyEvidence
{
    public const FRESHNESS_SECONDS = 900;

    public const COINCIDENCE_SECONDS = 300;

    public const CANDIDATE_LIMIT = 64;

    public static function freshness(string $observed, string $recorded, CarbonImmutable $asOf, string $minimum): string
    {
        $time = CarbonImmutable::parse($observed);
        $received = CarbonImmutable::parse($recorded);
        if ($time->greaterThan($asOf) || $time->greaterThan($received) || $received->greaterThan($asOf) || $time->lessThan(CarbonImmutable::parse($minimum))) {
            return 'invalid';
        }

        return $time->lessThan($asOf->subSeconds(self::FRESHNESS_SECONDS)) ? 'stale' : 'fresh';
    }

    /** $latest already contains only the newest STATUS per component, before validity filtering. */
    public static function correlate(string $topologyId, int $version, array $document, array $services, array $latest, CarbonImmutable $asOf): array
    {
        $graph = TopologyGraph::traversal($document);
        $byComponent = array_column($latest, null, 'component_id');
        $active = [];
        foreach ($services as $terminal => $service) {
            if ($service['active']) {
                $active[(string) $terminal] = $service['subscription_id'];
            }
        }
        $faults = [];
        $normal = [];
        $fresh = $stale = $inapplicable = 0;
        foreach ($latest as $entry) {
            if ($entry['applicability'] !== 'current' || $entry['freshness'] === 'invalid') {
                $inapplicable++;

                continue;
            }
            if ($entry['freshness'] !== 'fresh') {
                $stale++;

                continue;
            }
            $fresh++;
            $component = $entry['component_id'];
            if (($graph['nodes'][$component]['kind'] ?? null) !== 'terminal') {
                continue;
            }
            if (in_array($entry['status'], ['fault', 'los'], true)) {
                $faults[$component] = $entry;
            } elseif ($entry['status'] === 'normal') {
                $normal[$component] = $entry;
            }
        }
        $reported = $normalServices = [];
        foreach ($active as $terminal => $subscription) {
            if (isset($faults[$terminal]) && in_array($subscription, $faults[$terminal]['_eligible_services'], true)) {
                $reported[] = $subscription;
            } elseif (isset($normal[$terminal]) && in_array($subscription, $normal[$terminal]['_eligible_services'], true)) {
                $normalServices[] = $subscription;
            }
        }
        sort($reported, SORT_STRING);
        sort($normalServices, SORT_STRING);
        $candidates = [];
        $covered = [];
        foreach ($graph['nodes'] as $id => $node) {
            $id = (string) $id;
            $status = $byComponent[$id] ?? null;
            if ($node['kind'] !== 'terminal' && $status && $status['freshness'] === 'fresh'
                && $status['applicability'] === 'current' && in_array($status['status'], ['fault', 'los'], true)) {
                $candidates[] = self::candidate('reported_component_fault', $id, $topologyId, $version, $graph, [$status], $active, $reported, $normalServices);
                foreach ($faults as $terminal => $entry) {
                    if (in_array($id, $graph['paths'][$terminal], true)) {
                        $covered[$terminal] = true;
                    }
                }
            }
            if (count($graph['children'][$id] ?? []) < 2) {
                continue;
            }
            $descendantFaults = [];
            foreach ($faults as $terminal => $entry) {
                $position = array_search($id, $graph['paths'][$terminal], true);
                if ($position !== false && isset($graph['paths'][$terminal][$position + 1])) {
                    $entry['_branch'] = $graph['paths'][$terminal][$position + 1];
                    $descendantFaults[] = $entry;
                }
            }
            // Choose the most recent qualifying window, not the span of all fault reports.
            usort($descendantFaults, fn (array $a, array $b): int => strcmp($b['observed_at'], $a['observed_at']) ?: strcmp($b['id'], $a['id']));
            foreach ($descendantFaults as $anchor) {
                $upper = CarbonImmutable::parse($anchor['observed_at']);
                $lower = $upper->subSeconds(self::COINCIDENCE_SECONDS);
                $support = array_values(array_filter($descendantFaults, function (array $entry) use ($upper, $lower): bool {
                    $time = CarbonImmutable::parse($entry['observed_at']);

                    return $time->betweenIncluded($lower, $upper);
                }));
                if (count(array_unique(array_column($support, '_branch'))) < 2) {
                    continue;
                }
                $candidates[] = self::candidate('shared_path_indication', $id, $topologyId, $version, $graph, $support, $active, $reported, $normalServices);
                foreach ($support as $entry) {
                    $covered[$entry['component_id']] = true;
                }
                break;
            }
        }
        foreach ($faults as $terminal => $entry) {
            if (! isset($covered[$terminal])) {
                $candidates[] = self::candidate('terminal_report', (string) $terminal, $topologyId, $version, $graph, [$entry], $active, $reported, $normalServices);
            }
        }
        $count = count($candidates);
        $statuses = array_map(fn (array $entry): array => [
            'component_id' => $entry['component_id'], 'observation_id' => $entry['id'], 'status' => $entry['status'],
            'observed_at' => $entry['observed_at'], 'recorded_at' => $entry['recorded_at'],
            'freshness' => $entry['freshness'], 'applicability' => $entry['applicability'],
        ], $latest);

        return [
            'topology_id' => $topologyId, 'version' => $version, 'as_of' => $asOf->toISOString(),
            'source' => 'manual_field_report', 'freshness_seconds' => self::FRESHNESS_SECONDS,
            'coincidence_seconds' => self::COINCIDENCE_SECONDS, 'latest_statuses' => $statuses,
            'candidates' => array_slice($candidates, 0, self::CANDIDATE_LIMIT), 'candidate_count' => $count,
            'candidates_truncated' => $count > self::CANDIDATE_LIMIT,
            'counts' => [
                'mapped_services' => count($active), 'reported_services' => count($reported), 'normal_services' => count($normalServices),
                'unobserved_services' => count($active) - count($reported) - count($normalServices),
                'fresh_statuses' => $fresh, 'stale_statuses' => $stale, 'inapplicable_statuses' => $inapplicable,
            ],
        ];
    }

    private static function candidate(string $kind, string $component, string $topology, int $version, array $graph, array $support, array $active, array $reported, array $normal): array
    {
        $eligible = $support[0]['_eligible_services'];
        foreach ($support as $entry) {
            $eligible = array_intersect($eligible, $entry['_eligible_services']);
        }
        $mapped = [];
        foreach ($active as $terminal => $subscription) {
            if (in_array($component, $graph['paths'][$terminal], true) && in_array($subscription, $eligible, true)) {
                $mapped[] = $subscription;
            }
        }
        sort($mapped, SORT_STRING);
        $evidence = array_column($support, 'id');
        sort($evidence, SORT_STRING);
        $times = array_column($support, 'observed_at');
        sort($times, SORT_STRING);

        return [
            'id' => substr(hash('sha256', "$topology:$version:$kind:$component"), 0, 32),
            'kind' => $kind, 'component_id' => $component, 'enclosure_id' => $graph['nodes'][$component]['enclosure_id'],
            'evidence_ids' => $evidence, 'first_observed_at' => $times[0], 'last_observed_at' => $times[count($times) - 1],
            'mapped_service_ids' => $mapped, 'reported_service_ids' => array_values(array_intersect($mapped, $reported)),
            'normal_service_ids' => array_values(array_intersect($mapped, $normal)),
            'unobserved_service_ids' => array_values(array_diff($mapped, $reported, $normal)), 'conclusion' => 'indication',
        ];
    }
}
