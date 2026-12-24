<?php

namespace App\Domain\Network;

use InvalidArgumentException;

/**
 * Pure scenario calculation for one declared direction and wavelength.
 * Losses and optical limits are caller-supplied; no equipment defaults or live state.
 */
final class OpticalBudget
{
    private const EPSILON = 0.000000001;

    public static function calculate(array $scenario): array
    {
        self::fields($scenario, [
            'wavelength_nm', 'direction', 'tx_dbm', 'receiver_min_dbm', 'receiver_max_dbm',
            'required_margin_db', 'root', 'nodes', 'links',
        ], ['measurements'], 'scenario');
        $wavelength = $scenario['wavelength_nm'];
        if (! is_int($wavelength) || $wavelength < 400 || $wavelength > 2000) {
            self::invalid('wavelength_nm', 'must be an integer between 400 and 2000');
        }
        $direction = self::choice($scenario['direction'], ['downstream', 'upstream'], 'direction');
        $tx = self::number($scenario['tx_dbm'], -100, 50, 'tx_dbm');
        $minimum = self::number($scenario['receiver_min_dbm'], -100, 50, 'receiver_min_dbm');
        $maximum = self::number($scenario['receiver_max_dbm'], -100, 50, 'receiver_max_dbm');
        $margin = self::number($scenario['required_margin_db'], 0, 50, 'required_margin_db');
        if ($minimum >= $maximum) {
            self::invalid('receiver_min_dbm', 'must be below receiver_max_dbm');
        }
        $root = self::identifier($scenario['root'], 'root');
        $nodes = [];
        $ports = [];
        $bases = [];
        foreach (self::items($scenario['nodes'], 2, 256, 'nodes') as $i => $node) {
            if (! is_array($node)) {
                self::invalid("nodes.$i", 'must be an object');
            }
            $kind = self::choice($node['kind'] ?? null, ['root', 'splitter', 'terminal'], "nodes.$i.kind");
            self::fields($node, $kind === 'splitter' ? ['id', 'kind', 'splitter_type', 'outputs'] : ['id', 'kind'], [], "nodes.$i");
            $id = self::identifier($node['id'], "nodes.$i.id");
            if (isset($nodes[$id]) || ($kind === 'root' && $id !== $root)) {
                self::invalid("nodes.$i.id", 'must be unique, with exactly one declared root');
            }
            $nodes[$id] = $kind;
            $ports[$id] = [];
            if ($kind === 'root') {
                $ports[$id]['out'] = ['loss' => 0.0, 'basis' => 'none', 'ratio' => null, 'ideal' => null];
            } elseif ($kind === 'splitter') {
                $type = self::choice($node['splitter_type'], ['plc', 'fbt'], "nodes.$i.splitter_type");
                $outputs = self::items($node['outputs'], 2, 128, "nodes.$i.outputs");
                $ratioSum = 0.0;
                foreach ($outputs as $j => $output) {
                    $path = "nodes.$i.outputs.$j";
                    if (! is_array($output)) {
                        self::invalid($path, 'must be an object');
                    }
                    self::fields($output, $type === 'fbt' ? ['port', 'ratio_percent'] : ['port'], ['excess_loss_db', 'insertion_loss_db'], $path);
                    $port = self::identifier($output['port'], "$path.port");
                    if (isset($ports[$id][$port])) {
                        self::invalid("$path.port", 'must be unique within its splitter');
                    }
                    $ratio = $type === 'plc' ? 100 / count($outputs) : self::number($output['ratio_percent'], 0.000001, 100, "$path.ratio_percent");
                    $ratioSum += $ratio;
                    $ideal = -10 * log10($ratio / 100);
                    $hasExcess = array_key_exists('excess_loss_db', $output);
                    $hasInsertion = array_key_exists('insertion_loss_db', $output);
                    if ($hasExcess === $hasInsertion) {
                        self::invalid($path, 'requires exactly one of excess_loss_db or insertion_loss_db');
                    }
                    if ($hasExcess) {
                        $loss = $ideal + self::number($output['excess_loss_db'], 0, 100, "$path.excess_loss_db");
                        $basis = 'ratio_plus_excess';
                    } else {
                        // Full specified insertion already includes splitting and connector/excess losses.
                        $loss = self::number($output['insertion_loss_db'], 0, 100, "$path.insertion_loss_db");
                        $basis = 'specified_insertion';
                    }
                    $ports[$id][$port] = ['loss' => $loss, 'basis' => $basis, 'ratio' => $ratio, 'ideal' => $ideal];
                    $bases[$basis] = true;
                }
                if (abs($ratioSum - 100) > 0.000001) {
                    self::invalid("nodes.$i.outputs", 'FBT ratios must sum to 100 percent');
                }
            }
        }
        if (($nodes[$root] ?? null) !== 'root' || ! in_array('terminal', $nodes, true)) {
            self::invalid('nodes', 'requires the declared root and at least one terminal');
        }

        $children = [];
        $parents = [];
        $occupied = [];
        foreach (self::items($scenario['links'], 1, 512, 'links') as $i => $link) {
            if (! is_array($link)) {
                self::invalid("links.$i", 'must be an object');
            }
            self::fields($link, ['from', 'port', 'to', 'loss_db'], [], "links.$i");
            $from = self::identifier($link['from'], "links.$i.from");
            $to = self::identifier($link['to'], "links.$i.to");
            $port = self::identifier($link['port'], "links.$i.port");
            $loss = self::number($link['loss_db'], 0, 100, "links.$i.loss_db");
            if (! isset($nodes[$from], $nodes[$to], $ports[$from][$port]) || $to === $root || $from === $to) {
                self::invalid("links.$i", 'must connect a known output to a different non-root node');
            }
            if (isset($occupied[$from][$port]) || isset($parents[$to])) {
                self::invalid("links.$i", 'cannot reuse an output or give a node multiple inputs');
            }
            $parents[$to] = $from;
            $occupied[$from][$port] = true;
            $children[$from][] = ['from' => $from, 'to' => $to, 'port' => $port, 'loss' => $loss];
        }

        $measurements = [];
        foreach (self::items(array_key_exists('measurements', $scenario) ? $scenario['measurements'] : [], 0, 256, 'measurements') as $i => $measurement) {
            if (! is_array($measurement)) {
                self::invalid("measurements.$i", 'must be an object');
            }
            self::fields($measurement, ['terminal', 'received_dbm'], [], "measurements.$i");
            $terminal = self::identifier($measurement['terminal'], "measurements.$i.terminal");
            if (($nodes[$terminal] ?? null) !== 'terminal' || isset($measurements[$terminal])) {
                self::invalid("measurements.$i.terminal", 'must identify one known terminal without duplicates');
            }
            $measurements[$terminal] = self::number($measurement['received_dbm'], -100, 50, "measurements.$i.received_dbm");
        }

        $paths = [];
        $visited = [];
        $stack = [['node' => $root, 'path' => []]];
        while ($stack !== []) {
            $current = array_pop($stack);
            $id = $current['node'];
            if (isset($visited[$id]) || count($current['path']) > 64) {
                self::invalid('links', 'contains a cycle or exceeds 64 hops');
            }
            $visited[$id] = true;
            if ($nodes[$id] === 'terminal') {
                $route = $direction === 'upstream' ? array_reverse($current['path']) : $current['path'];
                $hops = [];
                $linkLoss = 0.0;
                $splitLoss = 0.0;
                foreach ($route as $link) {
                    $output = $ports[$link['from']][$link['port']];
                    $linkLoss += $link['loss'];
                    $splitLoss += $output['loss'];
                    $hops[] = [
                        'from' => $direction === 'upstream' ? $link['to'] : $link['from'],
                        'to' => $direction === 'upstream' ? $link['from'] : $link['to'],
                        'output_node' => $link['from'], 'output_port' => $link['port'],
                        'link_loss_db' => self::rounded($link['loss']), 'split_loss_db' => self::rounded($output['loss']),
                        'loss_basis' => $output['basis'], 'ratio_percent' => $output['ratio'] === null ? null : self::rounded($output['ratio']),
                        'ideal_split_loss_db' => $output['ideal'] === null ? null : self::rounded($output['ideal']),
                        'cumulative_loss_db' => self::rounded($linkLoss + $splitLoss),
                        'estimated_rx_dbm' => self::rounded($tx - $linkLoss - $splitLoss),
                    ];
                }
                $received = $tx - $linkLoss - $splitLoss;
                $measurement = null;
                if (array_key_exists($id, $measurements)) {
                    $measured = $measurements[$id];
                    $measurement = [
                        'received_dbm' => self::rounded($measured), 'delta_db' => self::rounded($measured - $received),
                        'unexplained_loss_db' => self::rounded($received - $measured),
                        ...self::assessment($measured, $minimum, $maximum, $margin),
                    ];
                }
                $paths[] = [
                    'terminal' => $id, 'transmitter' => $direction === 'upstream' ? $id : $root,
                    'receiver' => $direction === 'upstream' ? $root : $id, 'hops' => $hops,
                    'link_loss_db' => self::rounded($linkLoss), 'split_loss_db' => self::rounded($splitLoss),
                    'total_loss_db' => self::rounded($linkLoss + $splitLoss), 'estimated_rx_dbm' => self::rounded($received),
                    ...self::assessment($received, $minimum, $maximum, $margin), 'measurement' => $measurement,
                ];
            }
            foreach ($children[$id] ?? [] as $link) {
                $stack[] = ['node' => $link['to'], 'path' => [...$current['path'], $link]];
            }
        }
        if (count($visited) !== count($nodes)) {
            self::invalid('links', 'must form one connected rooted tree without cycles');
        }
        usort($paths, fn (array $a, array $b): int => strcmp($a['terminal'], $b['terminal']));
        $unused = [];
        foreach ($ports as $id => $outputs) {
            foreach ($outputs as $port => $output) {
                if (! isset($occupied[$id][$port])) {
                    $unused[] = ['node' => (string) $id, 'port' => (string) $port];
                }
            }
        }
        usort($unused, fn (array $a, array $b): int => [$a['node'], $a['port']] <=> [$b['node'], $b['port']]);

        return [
            'wavelength_nm' => $wavelength, 'direction' => $direction,
            'model' => count($bases) > 1 ? 'mixed' : (isset($bases['ratio_plus_excess']) ? 'theoretical' : 'specified'),
            'root' => $root, 'tx_dbm' => $tx, 'receiver_min_dbm' => $minimum, 'receiver_max_dbm' => $maximum,
            'required_margin_db' => $margin, 'paths' => $paths, 'unused_ports' => $unused,
        ];
    }

    private static function assessment(float $received, float $minimum, float $maximum, float $margin): array
    {
        $remaining = $received - $minimum - $margin;
        $status = match (true) {
            $received < $minimum - self::EPSILON => 'below_sensitivity',
            $received > $maximum + self::EPSILON => 'overload',
            $remaining < -self::EPSILON => 'margin_low',
            default => 'within_budget',
        };

        return [
            'receiver_margin_db' => self::rounded($received - $minimum),
            'overload_headroom_db' => self::rounded($maximum - $received),
            'remaining_margin_db' => self::rounded($remaining), 'status' => $status,
        ];
    }

    private static function fields(array $value, array $required, array $optional, string $path): void
    {
        if (array_diff($required, array_keys($value)) || array_diff(array_keys($value), [...$required, ...$optional])) {
            self::invalid($path, 'has missing or unsupported fields');
        }
    }

    private static function items(mixed $value, int $minimum, int $maximum, string $path): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) < $minimum || count($value) > $maximum) {
            self::invalid($path, "must be a list with $minimum to $maximum items");
        }

        return $value;
    }

    private static function identifier(mixed $value, string $path): string
    {
        if (! is_string($value) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $value)) {
            self::invalid($path, 'must be a 1 to 64 character identifier');
        }

        return $value;
    }

    private static function choice(mixed $value, array $choices, string $path): string
    {
        if (! is_string($value) || ! in_array($value, $choices, true)) {
            self::invalid($path, 'is unsupported');
        }

        return $value;
    }

    private static function number(mixed $value, float $minimum, float $maximum, string $path): float
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < $minimum || $value > $maximum) {
            self::invalid($path, "must be a finite number between $minimum and $maximum");
        }

        return (float) $value;
    }

    private static function rounded(float $value): float
    {
        $rounded = round($value, 6);

        return $rounded == 0.0 ? 0.0 : $rounded;
    }

    private static function invalid(string $path, string $message): never
    {
        throw new InvalidArgumentException("$path $message.");
    }
}
