<?php

namespace App\Domain\Network;

use Carbon\CarbonImmutable;

/** Automatic source evidence describes sessions, never an inferred optical fault. */
final class TopologyTelemetry
{
    public const FRESHNESS_SECONDS = 900;

    public const COINCIDENCE_SECONDS = 300;

    public const CANDIDATE_LIMIT = 64;

    public static function correlate(string $topology, int $version, array $document, array $active, array $services, array $polls, string $source, CarbonImmutable $asOf, int $queried): array
    {
        $graph = TopologyGraph::traversal($document);
        $ends = $observed = [];
        foreach ($services as $service) {
            if ($service['applicability'] !== 'current' || $service['freshness'] !== 'fresh') {
                continue;
            }
            if ($source === 'radius' && $service['signal'] === 'session_end_reported') {
                $ends[$service['component_id']] = $service;
            } elseif ($service['signal'] === 'session_observed') {
                $observed[$service['component_id']] = $service;
            }
        }
        $reportedIds = array_column($ends, 'subscription_id');
        $observedIds = array_column($observed, 'subscription_id');
        $candidates = $covered = [];
        foreach ($graph['nodes'] as $component => $node) {
            $component = (string) $component;
            if (count($graph['children'][$component] ?? []) < 2) {
                continue;
            }
            $descendants = [];
            foreach ($ends as $terminal => $entry) {
                $position = array_search($component, $graph['paths'][$terminal], true);
                if ($position !== false && isset($graph['paths'][$terminal][$position + 1])) {
                    $entry['_branch'] = $graph['paths'][$terminal][$position + 1];
                    $descendants[] = $entry;
                }
            }
            usort($descendants, fn (array $a, array $b): int => strcmp($b['observed_at'], $a['observed_at']) ?: strcmp($b['evidence_id'], $a['evidence_id']));
            foreach ($descendants as $anchor) {
                $upper = CarbonImmutable::parse($anchor['observed_at']);
                $lower = $upper->subSeconds(self::COINCIDENCE_SECONDS);
                $support = array_values(array_filter($descendants, fn (array $entry): bool => CarbonImmutable::parse($entry['observed_at'])->betweenIncluded($lower, $upper)));
                if (count(array_unique(array_column($support, '_branch'))) < 2) {
                    continue;
                }
                $candidates[] = self::candidate('shared_session_end_indication', $component, $topology, $version, $source, $graph, $support, $active, $reportedIds, $observedIds);
                foreach ($support as $entry) {
                    $covered[$entry['component_id']] = true;
                }
                break;
            }
        }
        foreach ($ends as $component => $entry) {
            if (! isset($covered[$component])) {
                $candidates[] = self::candidate('terminal_session_end', (string) $component, $topology, $version, $source, $graph, [$entry], $active, $reportedIds, $observedIds);
            }
        }
        $count = count($candidates);

        return [
            'topology_id' => $topology, 'version' => $version, 'as_of' => $asOf->toISOString(), 'source' => $source,
            'freshness_seconds' => self::FRESHNESS_SECONDS, 'coincidence_seconds' => self::COINCIDENCE_SECONDS,
            'services' => $services, 'polls' => $polls, 'candidates' => array_slice($candidates, 0, self::CANDIDATE_LIMIT),
            'candidate_count' => $count, 'candidates_truncated' => $count > self::CANDIDATE_LIMIT,
            'counts' => [
                'mapped_services' => count($services), 'active_services' => count($active), 'queried_services' => $queried,
                'session_observed_services' => count($observed), 'session_end_reported_services' => count($ends),
                'unknown_services' => count($services) - count($observed) - count($ends),
            ],
        ];
    }

    private static function candidate(string $kind, string $component, string $topology, int $version, string $source, array $graph, array $support, array $active, array $reported, array $observed): array
    {
        $mapped = [];
        foreach ($active as $terminal => $subscription) {
            if (in_array($component, $graph['paths'][$terminal], true)) {
                $mapped[] = $subscription;
            }
        }
        sort($mapped, SORT_STRING);
        $evidence = array_column($support, 'evidence_id');
        sort($evidence, SORT_STRING);
        $times = array_column($support, 'observed_at');
        sort($times, SORT_STRING);

        return [
            'id' => substr(hash('sha256', "$topology:$version:$source:$kind:$component"), 0, 32),
            'kind' => $kind, 'component_id' => $component, 'enclosure_id' => $graph['nodes'][$component]['enclosure_id'],
            'evidence_ids' => $evidence, 'first_observed_at' => $times[0], 'last_observed_at' => $times[count($times) - 1],
            'mapped_service_ids' => $mapped, 'reported_service_ids' => array_values(array_intersect($mapped, $reported)),
            'observed_service_ids' => array_values(array_intersect($mapped, $observed)),
            'unknown_service_ids' => array_values(array_diff($mapped, $reported, $observed)), 'conclusion' => 'indication',
        ];
    }
}
