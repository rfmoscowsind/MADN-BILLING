<?php

namespace Tests\Feature;

use App\Domain\Network\TopologyGraph;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TopologyGraphTest extends TestCase
{
    public function test_root_only_and_unterminated_construction_drafts_have_real_spare_capacity(): void
    {
        $document = $this->rootOnly();
        $normalized = TopologyGraph::normalize($document);
        $this->assertSame($document, $normalized);
        $capacity = TopologyGraph::capacity($document, []);
        $this->assertSame(1, $capacity['total_outputs']);
        $this->assertSame(1, $capacity['free_outputs']);
        $this->assertSame(0, $capacity['nodes'][0]['descendant_terminals']);
        $document['nodes'][] = $this->splitter('split');
        $document['links'][] = $this->link('a', 'pon', 'out', 'split');
        $capacity = TopologyGraph::capacity($document, []);
        $this->assertSame(3, $capacity['total_outputs']);
        $this->assertSame(1, $capacity['occupied_outputs']);
        $this->assertSame(2, $capacity['free_outputs']);
    }

    public function test_nested_splitters_use_output_occupancy_and_deduplicate_enclosure_descendants(): void
    {
        $document = $this->cascade();
        $services = [
            ['terminal' => 'direct', 'status' => 'pending_installation'],
            ['terminal' => 't20', 'status' => 'cancelled'],
            ['terminal' => 't80', 'status' => 'active'],
        ];
        $capacity = TopologyGraph::capacity($document, $services);
        $this->assertSame(7, $capacity['total_outputs']);
        $this->assertSame(5, $capacity['occupied_outputs']);
        $this->assertSame(2, $capacity['free_outputs']);
        $this->assertSame(3, $capacity['mapped_services']);
        $this->assertSame(1, $capacity['active_services']);
        $nodes = array_column($capacity['nodes'], null, 'node');
        $this->assertSame(4, $nodes['plc']['total_outputs']);
        $this->assertSame(2, $nodes['plc']['occupied_outputs']);
        $this->assertSame(3, $nodes['plc']['descendant_terminals']);
        $this->assertSame(2, $nodes['fbt']['descendant_terminals']);
        $this->assertSame(1, $nodes['t20']['descendant_terminals']);
        $this->assertSame(0, $nodes['t20']['active_services']);
        $this->assertSame(1, $nodes['pon']['occupied_outputs']);
        $this->assertSame(3, $nodes['pon']['mapped_services']);
        $enclosures = array_column($capacity['enclosures'], null, 'enclosure');
        $this->assertSame(3, $enclosures['cabinet']['descendant_terminals']);
        $this->assertSame(3, $enclosures['cabinet']['mapped_services']);
        $this->assertSame(7, $enclosures['cabinet']['total_outputs']);
        $this->assertSame(0, $enclosures['spare']['total_outputs']);
        $this->assertSame(0, $enclosures['spare']['descendant_terminals']);
        $traversal = TopologyGraph::traversal($document);
        $this->assertSame(['pon', 'plc', 'fbt', 't80'], $traversal['paths']['t80']);
        $this->assertSame('plc', $traversal['parents']['direct']);
        $this->assertSame(['p20', 'p80'], $traversal['ports']['fbt']);
    }

    public function test_reserved_or_faulty_outputs_reduce_free_capacity_and_cannot_be_connected(): void
    {
        $document = $this->cascade();
        $document['nodes'][1]['outputs'][2]['state'] = 'reserved';
        $document['nodes'][1]['outputs'][3]['state'] = 'faulty';
        $normalized = TopologyGraph::normalize($document);
        $normalizedNodes = array_column($normalized['nodes'], null, 'id');
        $this->assertSame('reserved', $normalizedNodes['plc']['outputs'][2]['state']);
        $this->assertSame('faulty', $normalizedNodes['plc']['outputs'][3]['state']);

        $capacity = TopologyGraph::capacity($document, []);
        $this->assertSame(7, $capacity['total_outputs']);
        $this->assertSame(5, $capacity['occupied_outputs']);
        $this->assertSame(1, $capacity['reserved_outputs']);
        $this->assertSame(1, $capacity['faulty_outputs']);
        $this->assertSame(0, $capacity['free_outputs']);
        $nodes = array_column($capacity['nodes'], null, 'node');
        $this->assertSame(0, $nodes['plc']['free_outputs']);
        $this->assertSame(1, $nodes['plc']['reserved_outputs']);
        $this->assertSame(1, $nodes['plc']['faulty_outputs']);
        $this->assertSame(1, $capacity['enclosures'][0]['reserved_outputs']);
        $this->assertSame(1, $capacity['enclosures'][0]['faulty_outputs']);

        foreach (['p3', 'p4'] as $blocked) {
            $attempt = $document;
            $attempt['links'][1]['port'] = $blocked;
            $this->assertInvalid($attempt, 'blocked output '.$blocked.' connected');
        }
        foreach (['', 'offline', 'failed', null, 0] as $invalid) {
            $attempt = $document;
            $attempt['nodes'][1]['outputs'][2]['state'] = $invalid;
            $this->assertInvalid($attempt, 'invalid inventory state');
        }
        $explicitAvailable = $this->cascade();
        $explicitAvailable['nodes'][1]['outputs'][2]['state'] = 'available';
        $this->assertSame(TopologyGraph::normalize($this->cascade()), TopologyGraph::normalize($explicitAvailable));
        $this->assertArrayNotHasKey('state', array_column(TopologyGraph::normalize($explicitAvailable)['nodes'], null, 'id')['plc']['outputs'][2]);
    }

    public function test_canonicalization_is_order_independent_and_preserves_numeric_looking_ids(): void
    {
        $document = $this->rootOnly();
        $document['name'] = '  Synthetic PON  ';
        $document['root'] = '1';
        $document['nodes'][0]['id'] = '1';
        $splitter = $this->splitter('01');
        $splitter['outputs'] = [['port' => '1'], ['port' => '01']];
        $document['nodes'][] = $splitter;
        $document['nodes'][] = $this->terminal('2');
        $document['nodes'][] = $this->terminal('02');
        $document['links'] = [
            $this->link('1', '1', 'out', '01'),
            $this->link('01', '01', '1', '2'),
            $this->link('2', '01', '01', '02'),
        ];
        $document['assignments'] = [['terminal' => '02', 'subscription_id' => 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA']];
        $canonical = TopologyGraph::normalize($document);
        $document['nodes'] = array_reverse($document['nodes']);
        $document['links'] = array_reverse($document['links']);
        $this->assertSame($canonical, TopologyGraph::normalize($document));
        $this->assertSame('Synthetic PON', $canonical['name']);
        $this->assertSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $canonical['assignments'][0]['subscription_id']);
        $this->assertSame(['01', '02', '1', '2'], array_column($canonical['nodes'], 'id'));
        $this->assertSame(['1', '01', '02'], TopologyGraph::traversal($document)['paths']['02']);
        $capacity = TopologyGraph::capacity($document, [['terminal' => '02', 'status' => 'active']]);
        $this->assertSame(2, $capacity['enclosures'][0]['descendant_terminals']);
        $this->assertSame(['01', '02', '1', '2'], array_column($capacity['nodes'], 'node'));
    }

    public function test_supplied_routes_and_manual_cable_length_are_independent_and_no_loss_is_invented(): void
    {
        $document = $this->cascade();
        $document['enclosures'][0]['latitude'] = 0;
        $document['enclosures'][0]['longitude'] = 0;
        $document['links'][0]['geometry'] = ['type' => 'LineString', 'coordinates' => [[180, 90], [-180, -90]]];
        $document['links'][0]['physical_length_m'] = 123.45;
        $normalized = TopologyGraph::normalize($document);
        $links = array_column($normalized['links'], null, 'id');
        $this->assertSame(123.45, $links['a']['physical_length_m']);
        $this->assertSame([[180.0, 90.0], [-180.0, -90.0]], $links['a']['geometry']['coordinates']);
        $this->assertArrayNotHasKey('loss_db', $links['a']);
        $this->assertArrayNotHasKey('observed_state', $normalized);
        $this->assertArrayNotHasKey('received_dbm', $normalized);
        $this->assertSame(null, $links['b']['physical_length_m']);
    }

    public function test_invalid_graphs_and_implicit_or_unsupported_fields_are_rejected(): void
    {
        foreach ([
            'extra-field', 'missing-field', 'duplicate-node', 'duplicate-enclosure', 'foreign-enclosure',
            'root-container', 'second-root', 'terminal-output', 'disconnected', 'reused-output', 'second-input',
            'self-link', 'root-input', 'unknown-port', 'cycle', 'ratio-sum', 'ratio-on-plc', 'one-output',
            'assignment-nonterminal', 'assignment-duplicate-service', 'assignment-duplicate-terminal', 'assignment-uuid',
            'unknown-link-field', 'control-label', 'oversized-label', 'nonstring-id',
        ] as $case) {
            $document = $this->cascade();
            switch ($case) {
                case 'extra-field': $document['observed_state'] = 'online';
                    break;
                case 'missing-field': unset($document['assignments']);
                    break;
                case 'duplicate-node': $document['nodes'][] = $document['nodes'][0];
                    break;
                case 'duplicate-enclosure': $document['enclosures'][] = $document['enclosures'][0];
                    break;
                case 'foreign-enclosure': $document['nodes'][1]['enclosure_id'] = 'other';
                    break;
                case 'root-container': $document['enclosures'][0]['kind'] = 'odp';
                    break;
                case 'second-root': $document['nodes'][3]['kind'] = 'root';
                    break;
                case 'terminal-output': $document['nodes'][3]['outputs'] = [['port' => 'out']];
                    break;
                case 'disconnected': array_pop($document['links']);
                    break;
                case 'reused-output': $document['links'][2]['port'] = 'p1';
                    break;
                case 'second-input': $document['links'][] = $this->link('other', 'plc', 'p3', 't20');
                    break;
                case 'self-link': $document['links'][0]['to'] = 'pon';
                    break;
                case 'root-input': $document['links'][1]['to'] = 'pon';
                    break;
                case 'unknown-port': $document['links'][0]['port'] = 'unlisted';
                    break;
                case 'cycle':
                    $document['links'][0] = $this->link('a', 'fbt', 'p80', 'plc');
                    $document['nodes'] = array_slice($document['nodes'], 0, 3);
                    $document['links'] = array_slice($document['links'], 0, 2);
                    break;
                case 'ratio-sum': $document['nodes'][2]['outputs'][0]['ratio_percent'] = 21;
                    break;
                case 'ratio-on-plc': $document['nodes'][1]['outputs'][0]['ratio_percent'] = 25;
                    break;
                case 'one-output': $document['nodes'][1]['outputs'] = [['port' => 'p1']];
                    break;
                case 'assignment-nonterminal': $document['assignments'] = [$this->assignment('plc')];
                    break;
                case 'assignment-duplicate-service': $document['assignments'] = [$this->assignment('t20'), $this->assignment('t80')];
                    break;
                case 'assignment-duplicate-terminal': $document['assignments'] = [$this->assignment('t20'), $this->assignment('t20')];
                    break;
                case 'assignment-uuid': $document['assignments'] = [['terminal' => 't20', 'subscription_id' => 'external']];
                    break;
                case 'unknown-link-field': $document['links'][0]['loss_db'] = 1;
                    break;
                case 'control-label': $document['nodes'][0]['label'] = "PON\nother";
                    break;
                case 'oversized-label': $document['name'] = str_repeat('a', 101);
                    break;
                case 'nonstring-id': $document['nodes'][0]['id'] = 1;
                    break;
            }
            $this->assertInvalid($document, $case);
        }
    }

    public function test_coordinates_lengths_and_fbt_ratios_require_finite_bounded_numbers(): void
    {
        foreach ([INF, -INF, NAN, '0', true, [], 90.000001] as $value) {
            $document = $this->cascade();
            $document['enclosures'][0]['latitude'] = $value;
            $document['enclosures'][0]['longitude'] = 0;
            $this->assertInvalid($document, 'latitude type/range');
        }
        foreach ([null, -180.000001, 180.000001] as $value) {
            $document = $this->cascade();
            $document['enclosures'][0]['latitude'] = 0;
            $document['enclosures'][0]['longitude'] = $value;
            $this->assertInvalid($document, 'coordinate pair/range');
        }
        foreach ([INF, -1, '100', 10000001] as $value) {
            $document = $this->cascade();
            $document['links'][0]['physical_length_m'] = $value;
            $this->assertInvalid($document, 'length type/range');
        }
        foreach ([0, INF, '20', null, -20] as $value) {
            $document = $this->cascade();
            $document['nodes'][2]['outputs'][0]['ratio_percent'] = $value;
            $this->assertInvalid($document, 'FBT ratio type/range');
        }
        foreach ([
            ['type' => 'Point', 'coordinates' => [[0, 0], [1, 1]]],
            ['type' => 'LineString', 'coordinates' => [[0, 0, 0], [1, 1, 1]]],
            ['type' => 'LineString', 'coordinates' => [[0, 0]]],
            ['type' => 'LineString', 'coordinates' => [[181, 0], [0, 0]]],
            ['type' => 'LineString', 'coordinates' => [[0, 0], [0, 0]], 'crs' => 'untrusted'],
        ] as $geometry) {
            $document = $this->cascade();
            $document['links'][0]['geometry'] = $geometry;
            $this->assertInvalid($document, 'geometry shape/range');
        }
    }

    public function test_depth_ports_and_route_position_limits_are_explicit_inclusive_bounds(): void
    {
        $document = $this->rootOnly();
        for ($i = 1; $i <= 64; $i++) {
            $document['nodes'][] = $this->splitter('n'.$i);
            $document['links'][] = $this->link('l'.$i, $i === 1 ? 'pon' : 'n'.($i - 1), $i === 1 ? 'out' : 'p1', 'n'.$i);
        }
        $this->assertCount(65, TopologyGraph::normalize($document)['nodes']);
        $document['nodes'][] = $this->splitter('n65');
        $document['links'][] = $this->link('l65', 'n64', 'p1', 'n65');
        $this->assertInvalid($document, 'more than 64 hops');

        $document = $this->rootOnly();
        for ($i = 1; $i <= 16; $i++) {
            $splitter = $this->splitter('n'.$i);
            $splitter['outputs'] = array_map(fn (int $port): array => ['port' => 'p'.$port], range(1, $i === 16 ? 127 : 128));
            $document['nodes'][] = $splitter;
            $document['links'][] = $this->link('l'.$i, $i === 1 ? 'pon' : 'n'.($i - 1), $i === 1 ? 'out' : 'p1', 'n'.$i);
        }
        $this->assertSame(2048, TopologyGraph::capacity($document, [])['total_outputs']);
        $document['nodes'][16]['outputs'][] = ['port' => 'p128'];
        $this->assertInvalid($document, 'more than 2048 outputs');

        $document = $this->rootOnly();
        $splitter = $this->splitter('split');
        $splitter['outputs'] = array_map(fn (int $port): array => ['port' => 'p'.$port], range(1, 128));
        $document['nodes'][] = $splitter;
        $document['links'][] = $this->link('root-link', 'pon', 'out', 'split');
        for ($i = 1; $i <= 128; $i++) {
            $document['nodes'][] = $this->terminal('t'.$i);
            $link = $this->link('l'.$i, 'split', 'p'.$i, 't'.$i);
            $link['geometry'] = ['type' => 'LineString', 'coordinates' => array_fill(0, 64, [0, 0])];
            $document['links'][] = $link;
        }
        $this->assertCount(129, TopologyGraph::normalize($document)['links']);
        $document['links'][0]['geometry'] = ['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1]]];
        $this->assertInvalid($document, 'more than 8192 route positions');
    }

    private function assertInvalid(array $document, string $case): void
    {
        try {
            TopologyGraph::normalize($document);
            $this->fail('Accepted invalid topology: '.$case);
        } catch (InvalidArgumentException $exception) {
            $this->assertNotSame('', $exception->getMessage(), $case);
        }
    }

    private function rootOnly(): array
    {
        return [
            'name' => 'Synthetic PON', 'olt_ref' => 'olt-demo', 'pon_ref' => '1/1', 'root' => 'pon',
            'enclosures' => [['id' => 'cabinet', 'label' => 'Synthetic OLT', 'kind' => 'olt', 'latitude' => null, 'longitude' => null]],
            'nodes' => [['id' => 'pon', 'label' => 'PON', 'kind' => 'root', 'enclosure_id' => 'cabinet']],
            'links' => [], 'assignments' => [],
        ];
    }

    private function cascade(): array
    {
        $document = $this->rootOnly();
        $document['enclosures'][] = ['id' => 'spare', 'label' => 'Unused enclosure', 'kind' => 'joint', 'latitude' => null, 'longitude' => null];
        $plc = $this->splitter('plc');
        $plc['outputs'] = [['port' => 'p1'], ['port' => 'p2'], ['port' => 'p3'], ['port' => 'p4']];
        $fbt = $this->splitter('fbt');
        $fbt['splitter_type'] = 'fbt';
        $fbt['outputs'] = [['port' => 'p20', 'ratio_percent' => 20], ['port' => 'p80', 'ratio_percent' => 80]];
        $document['nodes'] = [...$document['nodes'], $plc, $fbt, $this->terminal('direct'), $this->terminal('t20'), $this->terminal('t80')];
        $document['links'] = [
            $this->link('a', 'pon', 'out', 'plc'), $this->link('b', 'plc', 'p1', 'fbt'),
            $this->link('c', 'plc', 'p2', 'direct'), $this->link('d', 'fbt', 'p20', 't20'), $this->link('e', 'fbt', 'p80', 't80'),
        ];

        return $document;
    }

    private function splitter(string $id): array
    {
        return ['id' => $id, 'label' => $id, 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'plc', 'outputs' => [['port' => 'p1'], ['port' => 'p2']]];
    }

    private function terminal(string $id): array
    {
        return ['id' => $id, 'label' => $id, 'kind' => 'terminal', 'enclosure_id' => 'cabinet'];
    }

    private function link(string $id, string $from, string $port, string $to): array
    {
        return ['id' => $id, 'from' => $from, 'port' => $port, 'to' => $to, 'physical_length_m' => null, 'geometry' => null];
    }

    private function assignment(string $terminal): array
    {
        return ['terminal' => $terminal, 'subscription_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'];
    }
}
