<?php

namespace Tests\Feature;

use App\Domain\Network\OpticalBudget;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OpticalBudgetTest extends TestCase
{
    public function test_plc_and_custom_fbt_cascade_preserves_each_branch_and_spare_port(): void
    {
        $result = OpticalBudget::calculate($this->cascade());
        $paths = array_column($result['paths'], null, 'terminal');
        $this->assertSame('theoretical', $result['model']);
        $this->assertCount(3, $paths);
        $this->assertEqualsWithDelta(13.010300, $paths['t20']['total_loss_db'], 0.000001);
        $this->assertEqualsWithDelta(6.989700, $paths['t80']['total_loss_db'], 0.000001);
        $this->assertEqualsWithDelta(6.020600, $paths['direct']['total_loss_db'], 0.000001);
        $this->assertEqualsWithDelta(1.010300, $paths['t80']['estimated_rx_dbm'], 0.000001);
        $this->assertSame([['node' => 'plc', 'port' => 'p3'], ['node' => 'plc', 'port' => 'p4']], $result['unused_ports']);
        $this->assertSame('ratio_plus_excess', $paths['t80']['hops'][2]['loss_basis']);
        $this->assertSame(80.0, $paths['t80']['hops'][2]['ratio_percent']);
        $this->assertNull($paths['t80']['measurement']);
    }

    public function test_full_insertion_replaces_ideal_loss_and_manual_cable_loss_matches_opm(): void
    {
        $scenario = $this->cascade();
        foreach ($scenario['nodes'][1]['outputs'] as &$output) {
            unset($output['excess_loss_db']);
            $output['insertion_loss_db'] = 7;
        }
        unset($output);
        foreach ([8, 1.5] as $i => $loss) {
            unset($scenario['nodes'][2]['outputs'][$i]['excess_loss_db']);
            $scenario['nodes'][2]['outputs'][$i]['insertion_loss_db'] = $loss;
        }
        $scenario['links'][3]['loss_db'] = 8.3;
        $scenario['measurements'] = [['terminal' => 't80', 'received_dbm' => -8.8]];
        $result = OpticalBudget::calculate($scenario);
        $path = array_column($result['paths'], null, 'terminal')['t80'];
        $this->assertSame('specified', $result['model']);
        $this->assertSame(8.5, $path['split_loss_db']);
        $this->assertSame(8.3, $path['link_loss_db']);
        $this->assertSame(16.8, $path['total_loss_db']);
        $this->assertSame(-8.8, $path['estimated_rx_dbm']);
        $this->assertSame(0.0, $path['measurement']['delta_db']);
        $this->assertSame(0.0, $path['measurement']['unexplained_loss_db']);
        $this->assertSame('within_budget', $path['status']);
        $this->assertSame('specified_insertion', $path['hops'][2]['loss_basis']);
        $this->assertEqualsWithDelta(0.9691, $path['hops'][2]['ideal_split_loss_db'], 0.000001);
    }

    public function test_upstream_uses_its_own_wavelength_limits_and_losses_and_reverses_the_path(): void
    {
        $downstream = $this->cascade();
        $upstream = $downstream;
        $upstream['direction'] = 'upstream';
        $upstream['wavelength_nm'] = 1310;
        $upstream['tx_dbm'] = 2;
        $upstream['receiver_min_dbm'] = -30;
        $upstream['receiver_max_dbm'] = -5;
        $upstream['links'][0]['loss_db'] = 1.2;
        $upstream['nodes'][1]['outputs'][0]['excess_loss_db'] = 0.4;
        $down = array_column(OpticalBudget::calculate($downstream)['paths'], null, 'terminal')['t80'];
        $result = OpticalBudget::calculate($upstream);
        $up = array_column($result['paths'], null, 'terminal')['t80'];
        $this->assertSame(1310, $result['wavelength_nm']);
        $this->assertSame('t80', $up['transmitter']);
        $this->assertSame('olt', $up['receiver']);
        $this->assertSame(['t80', 'fbt', 'plc'], array_column($up['hops'], 'from'));
        $this->assertSame(['fbt', 'plc', 'olt'], array_column($up['hops'], 'to'));
        $this->assertSame('fbt', $up['hops'][0]['output_node']);
        $this->assertSame('p80', $up['hops'][0]['output_port']);
        $this->assertEqualsWithDelta(1.6, $up['total_loss_db'] - $down['total_loss_db'], 0.000001);
        $this->assertEqualsWithDelta(-6.5897, $up['estimated_rx_dbm'], 0.000001);
        $this->assertSame('within_budget', $up['status']);
        $this->assertSame(1490, $downstream['wavelength_nm']);
        $this->assertSame(0, $downstream['links'][0]['loss_db']);
    }

    public function test_receiver_sensitivity_overload_and_reserve_are_distinct_inclusive_boundaries(): void
    {
        foreach ([35 => 'below_sensitivity', 28 => 'margin_low', 27 => 'within_budget', 8 => 'within_budget', 7 => 'overload'] as $loss => $expected) {
            $scenario = $this->direct();
            $scenario['links'][0]['loss_db'] = $loss;
            $path = OpticalBudget::calculate($scenario)['paths'][0];
            $this->assertSame($expected, $path['status'], "Incorrect assessment at $loss dB loss.");
            $this->assertSame((float) (30 - $loss), $path['receiver_margin_db']);
            $this->assertSame((float) ($loss - 8), $path['overload_headroom_db']);
            $this->assertSame((float) (27 - $loss), $path['remaining_margin_db']);
        }
    }

    public function test_measurement_delta_never_rewrites_estimate_or_invents_a_fault(): void
    {
        $scenario = $this->direct();
        $scenario['links'][0]['loss_db'] = 20;
        $scenario['measurements'] = [['terminal' => 'onu', 'received_dbm' => -25]];
        $path = OpticalBudget::calculate($scenario)['paths'][0];
        $this->assertSame(-20.0, $path['estimated_rx_dbm']);
        $this->assertSame(-5.0, $path['measurement']['delta_db']);
        $this->assertSame(5.0, $path['measurement']['unexplained_loss_db']);
        $this->assertArrayNotHasKey('fault', $path['measurement']);
        $scenario['measurements'][0]['received_dbm'] = 0;
        $zero = OpticalBudget::calculate($scenario)['paths'][0]['measurement'];
        $this->assertSame(0.0, $zero['received_dbm']);
        $this->assertSame(-20.0, $zero['unexplained_loss_db']);
        $this->assertSame('overload', $zero['status']);
    }

    public function test_alternative_scenarios_are_independent_and_support_nonstandard_port_counts(): void
    {
        $baseline = $this->cascade();
        $before = $baseline;
        $first = OpticalBudget::calculate($baseline);
        $alternative = $baseline;
        array_pop($alternative['nodes'][1]['outputs']);
        $alternative['nodes'][2]['outputs'][0]['ratio_percent'] = 25;
        $alternative['nodes'][2]['outputs'][1]['ratio_percent'] = 75;
        unset($alternative['nodes'][2]['outputs'][1]['excess_loss_db']);
        $alternative['nodes'][2]['outputs'][1]['insertion_loss_db'] = 1.6;
        $changed = OpticalBudget::calculate($alternative);
        $paths = array_column($changed['paths'], null, 'terminal');
        $this->assertSame('mixed', $changed['model']);
        $this->assertEqualsWithDelta(4.771213, $paths['direct']['total_loss_db'], 0.000001);
        $this->assertEqualsWithDelta(10.791812, $paths['t20']['total_loss_db'], 0.000001);
        $this->assertSame($before, $baseline);
        $this->assertSame($first, OpticalBudget::calculate($baseline));
    }

    public function test_invalid_numeric_ratios_loss_modes_and_measurements_are_rejected(): void
    {
        foreach ([INF, -INF, NAN, '8', true, null] as $value) {
            $scenario = $this->cascade();
            $scenario['tx_dbm'] = $value;
            $this->assertInvalid($scenario, 'nonfinite or nonnumeric transmitter power');
        }
        $changes = [
            fn (array $s): array => array_replace($s, ['wavelength_nm' => 1490.0]),
            fn (array $s): array => array_replace($s, ['wavelength_nm' => 2001]),
            fn (array $s): array => array_replace($s, ['receiver_min_dbm' => -8]),
            fn (array $s): array => array_replace($s, ['required_margin_db' => -1]),
            fn (array $s): array => array_replace($s, ['live_topology_id' => 'not-a-scenario-field']),
            fn (array $s): array => array_replace($s, ['measurements' => null]),
        ];
        foreach ($changes as $change) {
            $this->assertInvalid($change($this->cascade()), 'invalid scenario settings');
        }
        foreach ([0, -1, 101, 19] as $ratio) {
            $scenario = $this->cascade();
            $scenario['nodes'][2]['outputs'][0]['ratio_percent'] = $ratio;
            $this->assertInvalid($scenario, 'invalid FBT ratio or total');
        }
        foreach (['both', 'missing', 'negative', 'unknown-measurement', 'duplicate-measurement', 'null-measurement'] as $case) {
            $scenario = $this->cascade();
            match ($case) {
                'both' => $scenario['nodes'][1]['outputs'][0]['insertion_loss_db'] = 7,
                'missing' => $scenario['nodes'][1]['outputs'][0] = ['port' => 'p1'],
                'negative' => $scenario['links'][0]['loss_db'] = -0.1,
                'unknown-measurement' => $scenario['measurements'] = [['terminal' => 'missing', 'received_dbm' => -10]],
                'duplicate-measurement' => $scenario['measurements'] = [['terminal' => 't80', 'received_dbm' => -10], ['terminal' => 't80', 'received_dbm' => -11]],
                'null-measurement' => $scenario['measurements'] = [['terminal' => 't80', 'received_dbm' => null]],
            };
            $this->assertInvalid($scenario, $case);
        }
    }

    public function test_occupied_ports_shared_children_cycles_and_disconnected_nodes_are_rejected(): void
    {
        foreach (['occupied', 'shared-child', 'cycle', 'unconnected', 'terminal-output', 'duplicate-node', 'duplicate-port'] as $case) {
            $scenario = $this->cascade();
            match ($case) {
                'occupied' => $scenario['links'][4]['port'] = 'p1',
                'shared-child' => $scenario['links'][4]['to'] = 't80',
                'cycle' => $scenario['links'][0]['to'] = 'olt',
                'unconnected' => $scenario['nodes'][] = ['id' => 'unconnected', 'kind' => 'terminal'],
                'terminal-output' => $scenario['links'][4]['from'] = 't80',
                'duplicate-node' => $scenario['nodes'][] = $scenario['nodes'][0],
                'duplicate-port' => $scenario['nodes'][1]['outputs'][1]['port'] = 'p1',
            };
            $this->assertInvalid($scenario, $case);
        }
        $scenario = $this->direct();
        foreach (['a', 'b'] as $id) {
            $scenario['nodes'][] = ['id' => $id, 'kind' => 'splitter', 'splitter_type' => 'plc', 'outputs' => [
                ['port' => 'p1', 'excess_loss_db' => 0], ['port' => 'p2', 'excess_loss_db' => 0],
            ]];
        }
        $scenario['links'][] = ['from' => 'a', 'port' => 'p1', 'to' => 'b', 'loss_db' => 0];
        $scenario['links'][] = ['from' => 'b', 'port' => 'p1', 'to' => 'a', 'loss_db' => 0];
        $this->assertInvalid($scenario, 'disconnected cycle');
    }

    public function test_topology_size_and_depth_are_bounded(): void
    {
        $scenario = $this->direct();
        for ($i = 0; $i < 255; $i++) {
            $scenario['nodes'][] = ['id' => 'spare'.$i, 'kind' => 'terminal'];
        }
        $this->assertInvalid($scenario, 'node limit');
        $scenario = $this->direct();
        $scenario['nodes'] = [['id' => 'olt', 'kind' => 'root']];
        $scenario['links'] = [];
        for ($i = 1; $i <= 64; $i++) {
            $scenario['nodes'][] = ['id' => 'split'.$i, 'kind' => 'splitter', 'splitter_type' => 'plc', 'outputs' => [
                ['port' => 'p1', 'excess_loss_db' => 0], ['port' => 'p2', 'excess_loss_db' => 0],
            ]];
            $scenario['links'][] = ['from' => $i === 1 ? 'olt' : 'split'.($i - 1), 'port' => $i === 1 ? 'out' : 'p1', 'to' => 'split'.$i, 'loss_db' => 0];
        }
        $scenario['nodes'][] = ['id' => 'onu', 'kind' => 'terminal'];
        $scenario['links'][] = ['from' => 'split64', 'port' => 'p1', 'to' => 'onu', 'loss_db' => 0];
        $this->assertInvalid($scenario, 'depth limit');
    }

    private function assertInvalid(array $scenario, string $case): void
    {
        try {
            OpticalBudget::calculate($scenario);
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());

            return;
        }
        $this->fail('Expected invalid optical scenario: '.$case);
    }

    private function direct(): array
    {
        return [
            'wavelength_nm' => 1490, 'direction' => 'downstream', 'tx_dbm' => 0,
            'receiver_min_dbm' => -30, 'receiver_max_dbm' => -8, 'required_margin_db' => 3, 'root' => 'olt',
            'nodes' => [['id' => 'olt', 'kind' => 'root'], ['id' => 'onu', 'kind' => 'terminal']],
            'links' => [['from' => 'olt', 'port' => 'out', 'to' => 'onu', 'loss_db' => 20]],
        ];
    }

    private function cascade(): array
    {
        return [
            'wavelength_nm' => 1490, 'direction' => 'downstream', 'tx_dbm' => 8,
            'receiver_min_dbm' => -28, 'receiver_max_dbm' => -8, 'required_margin_db' => 3, 'root' => 'olt',
            'nodes' => [
                ['id' => 'olt', 'kind' => 'root'],
                ['id' => 'plc', 'kind' => 'splitter', 'splitter_type' => 'plc', 'outputs' => [
                    ['port' => 'p1', 'excess_loss_db' => 0], ['port' => 'p2', 'excess_loss_db' => 0],
                    ['port' => 'p3', 'excess_loss_db' => 0], ['port' => 'p4', 'excess_loss_db' => 0],
                ]],
                ['id' => 'fbt', 'kind' => 'splitter', 'splitter_type' => 'fbt', 'outputs' => [
                    ['port' => 'p20', 'ratio_percent' => 20, 'excess_loss_db' => 0],
                    ['port' => 'p80', 'ratio_percent' => 80, 'excess_loss_db' => 0],
                ]],
                ['id' => 't20', 'kind' => 'terminal'], ['id' => 't80', 'kind' => 'terminal'], ['id' => 'direct', 'kind' => 'terminal'],
            ],
            'links' => [
                ['from' => 'olt', 'port' => 'out', 'to' => 'plc', 'loss_db' => 0],
                ['from' => 'plc', 'port' => 'p1', 'to' => 'fbt', 'loss_db' => 0],
                ['from' => 'fbt', 'port' => 'p20', 'to' => 't20', 'loss_db' => 0],
                ['from' => 'fbt', 'port' => 'p80', 'to' => 't80', 'loss_db' => 0],
                ['from' => 'plc', 'port' => 'p2', 'to' => 'direct', 'loss_db' => 0],
            ],
        ];
    }
}
