<?php

namespace Tests\Feature;

use App\Domain\Network\TopologyEvidence;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class TopologyEvidenceTest extends TestCase
{
    public function test_freshness_has_an_inclusive_window_and_never_accepts_future_or_pre_revision_evidence(): void
    {
        $asOf = CarbonImmutable::parse('2026-12-18T00:20:00Z');
        $minimum = '2026-12-18T00:00:00Z';
        $this->assertSame('fresh', TopologyEvidence::freshness('2026-12-18T00:05:00Z', '2026-12-18T00:19:00Z', $asOf, $minimum));
        $this->assertSame('stale', TopologyEvidence::freshness('2026-12-18T00:04:59.999999Z', '2026-12-18T00:19:00Z', $asOf, $minimum));
        $this->assertSame('invalid', TopologyEvidence::freshness('2026-12-18T00:20:00.000001Z', '2026-12-18T00:20:00.000001Z', $asOf, $minimum));
        $this->assertSame('invalid', TopologyEvidence::freshness('2026-12-18T00:19:00Z', '2026-12-18T00:20:00.000001Z', $asOf, $minimum));
        $this->assertSame('invalid', TopologyEvidence::freshness('2026-12-18T00:19:00Z', '2026-12-18T00:18:00Z', $asOf, $minimum));
        $this->assertSame('invalid', TopologyEvidence::freshness('2026-12-17T23:59:59Z', '2026-12-18T00:19:00Z', $asOf, $minimum));
    }

    public function test_candidate_output_is_bounded_and_reports_true_total_without_promoting_unknown_device_state(): void
    {
        $document = [
            'name' => 'Synthetic bounded plant', 'olt_ref' => 'synthetic', 'pon_ref' => '1/1', 'root' => 'root',
            'enclosures' => [['id' => 'cabinet', 'label' => 'Synthetic cabinet', 'kind' => 'olt', 'latitude' => null, 'longitude' => null]],
            'nodes' => [
                ['id' => 'root', 'label' => 'PON', 'kind' => 'root', 'enclosure_id' => 'cabinet'],
                ['id' => 'hub', 'label' => 'Hub', 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'plc', 'outputs' => array_map(fn (int $i): array => ['port' => 'p'.$i], range(1, 65))],
            ],
            'links' => [['id' => 'root-link', 'from' => 'root', 'port' => 'out', 'to' => 'hub', 'physical_length_m' => null, 'geometry' => null]],
            'assignments' => [],
        ];
        $latest = [$this->statusReport('hub')];
        for ($i = 1; $i <= 65; $i++) {
            $id = 'branch'.$i;
            $document['nodes'][] = ['id' => $id, 'label' => 'Branch '.$i, 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'plc', 'outputs' => [['port' => 'p1'], ['port' => 'p2']]];
            $document['links'][] = ['id' => 'link'.$i, 'from' => 'hub', 'port' => 'p'.$i, 'to' => $id, 'physical_length_m' => null, 'geometry' => null];
            $latest[] = $this->statusReport($id);
        }
        $data = TopologyEvidence::correlate('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 1, $document, [], $latest, CarbonImmutable::parse('2026-12-18T00:01:00Z'));
        $this->assertSame(66, $data['candidate_count']);
        $this->assertTrue($data['candidates_truncated']);
        $this->assertCount(64, $data['candidates']);
        $this->assertSame(66, $data['counts']['fresh_statuses']);
        $this->assertSame(0, $data['counts']['reported_services']);
        $this->assertSame(0, $data['counts']['mapped_services']);
        foreach ($data['candidates'] as $candidate) {
            $this->assertSame('reported_component_fault', $candidate['kind']);
            $this->assertSame('indication', $candidate['conclusion']);
            $this->assertSame([], $candidate['mapped_service_ids']);
            $this->assertSame([], $candidate['reported_service_ids']);
        }
    }

    private function statusReport(string $component): array
    {
        return ['id' => $component.'-report', 'component_id' => $component, 'status' => 'fault',
            'observed_at' => '2026-12-18T00:00:30.000000Z', 'recorded_at' => '2026-12-18T00:00:30.000000Z',
            'freshness' => 'fresh', 'applicability' => 'current', '_eligible_services' => []];
    }
}
