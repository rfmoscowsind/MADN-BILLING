<?php

namespace App\Domain\Network;

use InvalidArgumentException;

/** Operator-documented physical tree. It never supplies live state or optical loss. */
final class TopologyGraph
{
    public static function normalize(array $document): array
    {
        self::fields($document, ['name', 'olt_ref', 'pon_ref', 'root', 'enclosures', 'nodes', 'links', 'assignments'], [], 'document');
        $name = self::label($document['name'], 'name');
        $olt = self::reference($document['olt_ref'], 'olt_ref');
        $pon = self::reference($document['pon_ref'], 'pon_ref');
        $root = self::identifier($document['root'], 'root');
        $enclosures = [];
        foreach (self::items($document['enclosures'], 1, 128, 'enclosures') as $i => $entry) {
            self::object($entry, "enclosures.$i");
            self::fields($entry, ['id', 'label', 'kind', 'latitude', 'longitude'], [], "enclosures.$i");
            $id = self::identifier($entry['id'], "enclosures.$i.id");
            if (isset($enclosures[$id])) {
                self::invalid("enclosures.$i.id", 'must be unique');
            }
            $latitude = $entry['latitude'];
            $longitude = $entry['longitude'];
            if (($latitude === null) !== ($longitude === null)) {
                self::invalid("enclosures.$i", 'requires both coordinates or neither');
            }
            $enclosures[$id] = [
                'id' => $id, 'label' => self::label($entry['label'], "enclosures.$i.label"),
                'kind' => self::choice($entry['kind'], ['olt', 'odc', 'odp', 'customer', 'joint'], "enclosures.$i.kind"),
                'latitude' => $latitude === null ? null : self::number($latitude, -90, 90, "enclosures.$i.latitude"),
                'longitude' => $longitude === null ? null : self::number($longitude, -180, 180, "enclosures.$i.longitude"),
            ];
        }

        $nodes = [];
        $ports = [];
        $portCount = 0;
        foreach (self::items($document['nodes'], 1, 256, 'nodes') as $i => $entry) {
            self::object($entry, "nodes.$i");
            $kind = self::choice($entry['kind'] ?? null, ['root', 'splitter', 'terminal'], "nodes.$i.kind");
            self::fields($entry, $kind === 'splitter'
                ? ['id', 'label', 'kind', 'enclosure_id', 'splitter_type', 'outputs']
                : ['id', 'label', 'kind', 'enclosure_id'], [], "nodes.$i");
            $id = self::identifier($entry['id'], "nodes.$i.id");
            $enclosure = self::identifier($entry['enclosure_id'], "nodes.$i.enclosure_id");
            if (isset($nodes[$id]) || ($kind === 'root' && $id !== $root)) {
                self::invalid("nodes.$i.id", 'must be unique with exactly one declared root');
            }
            if (! isset($enclosures[$enclosure]) || ($kind === 'root' && $enclosures[$enclosure]['kind'] !== 'olt')) {
                self::invalid("nodes.$i.enclosure_id", 'must reference an enclosure; the root requires an OLT enclosure');
            }
            $node = ['id' => $id, 'label' => self::label($entry['label'], "nodes.$i.label"), 'kind' => $kind, 'enclosure_id' => $enclosure];
            $ports[$id] = [];
            if ($kind === 'root') {
                $ports[$id]['out'] = 'available';
                $portCount++;
            }
            if ($kind === 'splitter') {
                $type = self::choice($entry['splitter_type'], ['plc', 'fbt'], "nodes.$i.splitter_type");
                $outputs = [];
                $sum = 0.0;
                foreach (self::items($entry['outputs'], 2, 128, "nodes.$i.outputs") as $j => $output) {
                    $path = "nodes.$i.outputs.$j";
                    self::object($output, $path);
                    self::fields($output, $type === 'fbt' ? ['port', 'ratio_percent'] : ['port'], ['state'], $path);
                    $port = self::identifier($output['port'], "$path.port");
                    if (isset($ports[$id][$port])) {
                        self::invalid("$path.port", 'must be unique within its component');
                    }
                    $state = array_key_exists('state', $output)
                        ? self::choice($output['state'], ['available', 'reserved', 'faulty'], "$path.state") : 'available';
                    $ports[$id][$port] = $state;
                    $normalized = ['port' => $port];
                    if ($state !== 'available') {
                        $normalized['state'] = $state;
                    }
                    if ($type === 'fbt') {
                        $ratio = self::number($output['ratio_percent'], 0.000001, 100, "$path.ratio_percent");
                        $sum += $ratio;
                        $normalized['ratio_percent'] = $ratio;
                    }
                    $outputs[] = $normalized;
                    $portCount++;
                }
                if ($type === 'fbt' && abs($sum - 100) > 0.000001) {
                    self::invalid("nodes.$i.outputs", 'FBT ratios must sum to 100 percent');
                }
                usort($outputs, fn (array $a, array $b): int => strcmp($a['port'], $b['port']));
                $node['splitter_type'] = $type;
                $node['outputs'] = $outputs;
            }
            if ($portCount > 2048) {
                self::invalid('nodes', 'exceeds 2048 total output ports');
            }
            $nodes[$id] = $node;
        }
        if (($nodes[$root]['kind'] ?? null) !== 'root') {
            self::invalid('root', 'must identify the one root component');
        }

        $links = [];
        $parents = [];
        $children = [];
        $occupied = [];
        $vertices = 0;
        foreach (self::items($document['links'], 0, 512, 'links') as $i => $entry) {
            $path = "links.$i";
            self::object($entry, $path);
            self::fields($entry, ['id', 'from', 'port', 'to', 'physical_length_m', 'geometry'], [], $path);
            $id = self::identifier($entry['id'], "$path.id");
            $from = self::identifier($entry['from'], "$path.from");
            $port = self::identifier($entry['port'], "$path.port");
            $to = self::identifier($entry['to'], "$path.to");
            if (isset($links[$id])) {
                self::invalid("$path.id", 'must be unique');
            }
            if (! isset($nodes[$from], $nodes[$to], $ports[$from][$port]) || $from === $to || $to === $root) {
                self::invalid($path, 'must connect a known output to a different non-root component');
            }
            if ($ports[$from][$port] !== 'available') {
                self::invalid("$path.port", 'cannot connect a reserved or faulty output');
            }
            if (isset($parents[$to]) || isset($occupied[$from][$port])) {
                self::invalid($path, 'cannot reuse an output or give a component multiple inputs');
            }
            $parents[$to] = $from;
            $children[$from][] = $to;
            $occupied[$from][$port] = true;
            $geometry = null;
            if ($entry['geometry'] !== null) {
                self::object($entry['geometry'], "$path.geometry");
                self::fields($entry['geometry'], ['type', 'coordinates'], [], "$path.geometry");
                self::choice($entry['geometry']['type'], ['LineString'], "$path.geometry.type");
                $coordinates = [];
                foreach (self::items($entry['geometry']['coordinates'], 2, 64, "$path.geometry.coordinates") as $j => $position) {
                    $position = self::items($position, 2, 2, "$path.geometry.coordinates.$j");
                    $coordinates[] = [
                        self::number($position[0], -180, 180, "$path.geometry.coordinates.$j.0"),
                        self::number($position[1], -90, 90, "$path.geometry.coordinates.$j.1"),
                    ];
                    $vertices++;
                }
                $geometry = ['type' => 'LineString', 'coordinates' => $coordinates];
            }
            if ($vertices > 8192) {
                self::invalid('links', 'exceeds 8192 total route positions');
            }
            $links[$id] = [
                'id' => $id, 'from' => $from, 'port' => $port, 'to' => $to,
                'physical_length_m' => $entry['physical_length_m'] === null ? null
                    : self::number($entry['physical_length_m'], 0, 10000000, "$path.physical_length_m"),
                'geometry' => $geometry,
            ];
        }
        $visited = [];
        $stack = [[$root, 0]];
        while ($stack !== []) {
            [$id, $depth] = array_pop($stack);
            if (isset($visited[$id]) || $depth > 64) {
                self::invalid('links', 'contains a cycle or exceeds 64 hops');
            }
            $visited[$id] = true;
            foreach ($children[$id] ?? [] as $child) {
                $stack[] = [$child, $depth + 1];
            }
        }
        if (count($visited) !== count($nodes)) {
            self::invalid('links', 'must form one connected rooted tree without cycles');
        }

        $assignments = [];
        $subscriptions = [];
        foreach (self::items($document['assignments'], 0, 256, 'assignments') as $i => $entry) {
            self::object($entry, "assignments.$i");
            self::fields($entry, ['terminal', 'subscription_id'], [], "assignments.$i");
            $terminal = self::identifier($entry['terminal'], "assignments.$i.terminal");
            $subscription = self::uuid($entry['subscription_id'], "assignments.$i.subscription_id");
            if (($nodes[$terminal]['kind'] ?? null) !== 'terminal' || isset($assignments[$terminal]) || isset($subscriptions[$subscription])) {
                self::invalid("assignments.$i", 'requires one known terminal and one subscription without duplicates');
            }
            $subscriptions[$subscription] = true;
            $assignments[$terminal] = ['terminal' => $terminal, 'subscription_id' => $subscription];
        }
        foreach ([&$enclosures, &$nodes, &$links, &$assignments] as &$entries) {
            ksort($entries, SORT_STRING);
        }
        unset($entries);

        return [
            'name' => $name, 'olt_ref' => $olt, 'pon_ref' => $pon, 'root' => $root,
            'enclosures' => array_values($enclosures), 'nodes' => array_values($nodes),
            'links' => array_values($links), 'assignments' => array_values($assignments),
        ];
    }

    /** Each path includes the declared root and the component itself. */
    public static function traversal(array $document): array
    {
        $document = self::normalize($document);
        $nodes = array_column($document['nodes'], null, 'id');
        $enclosures = array_column($document['enclosures'], null, 'id');
        $parents = [];
        $children = [];
        $ports = [];
        foreach ($nodes as $id => $node) {
            $ports[$id] = match ($node['kind']) {
                'root' => ['out'],
                'splitter' => array_column($node['outputs'], 'port'),
                default => [],
            };
        }
        foreach ($document['links'] as $link) {
            $parents[$link['to']] = $link['from'];
            $children[$link['from']][] = $link['to'];
        }
        $paths = [];
        $stack = [[$document['root'], []]];
        while ($stack !== []) {
            [$id, $ancestors] = array_pop($stack);
            $paths[$id] = [...$ancestors, $id];
            foreach ($children[$id] ?? [] as $child) {
                $stack[] = [$child, $paths[$id]];
            }
        }

        return compact('nodes', 'enclosures', 'parents', 'children', 'ports', 'paths');
    }

    public static function capacity(array $document, array $services): array
    {
        $graph = self::traversal($document);
        $descendants = [];
        foreach ($graph['nodes'] as $id => $node) {
            if ($node['kind'] === 'terminal') {
                foreach ($graph['paths'][$id] as $ancestor) {
                    $descendants[$ancestor][(string) $id] = true;
                }
            }
        }
        $mapped = array_column($services, null, 'terminal');
        $used = [];
        foreach ($document['links'] as $link) {
            $used[$link['from']][$link['port']] = true;
        }
        $enclosures = [];
        foreach ($graph['enclosures'] as $id => $enclosure) {
            $enclosures[$id] = ['enclosure' => (string) $id, 'total_outputs' => 0, 'occupied_outputs' => 0, 'reserved_outputs' => 0, 'faulty_outputs' => 0, 'free_outputs' => 0, 'terminals' => []];
        }
        $nodes = [];
        $total = 0;
        $occupied = 0;
        $reservedTotal = 0;
        $faultyTotal = 0;
        foreach ($graph['nodes'] as $id => $node) {
            $outputs = count($graph['ports'][$id]);
            $taken = count($used[$id] ?? []);
            $reserved = count(array_filter($node['outputs'] ?? [], fn (array $port): bool => ($port['state'] ?? 'available') === 'reserved'));
            $faulty = count(array_filter($node['outputs'] ?? [], fn (array $port): bool => ($port['state'] ?? 'available') === 'faulty'));
            $free = $outputs - $taken - $reserved - $faulty;
            $terms = $descendants[$id] ?? [];
            $nodes[] = [
                'node' => (string) $id, 'total_outputs' => $outputs, 'occupied_outputs' => $taken,
                'reserved_outputs' => $reserved, 'faulty_outputs' => $faulty, 'free_outputs' => $free,
                ...self::serviceCounts($terms, $mapped),
            ];
            $container = &$enclosures[$node['enclosure_id']];
            $container['total_outputs'] += $outputs;
            $container['occupied_outputs'] += $taken;
            $container['reserved_outputs'] += $reserved;
            $container['faulty_outputs'] += $faulty;
            $container['free_outputs'] += $free;
            $container['terminals'] += $terms;
            unset($container);
            $total += $outputs;
            $occupied += $taken;
            $reservedTotal += $reserved;
            $faultyTotal += $faulty;
        }
        foreach ($enclosures as &$enclosure) {
            $enclosure = [...$enclosure, ...self::serviceCounts($enclosure['terminals'], $mapped)];
            unset($enclosure['terminals']);
        }
        unset($enclosure);

        return [
            'total_outputs' => $total, 'occupied_outputs' => $occupied,
            'reserved_outputs' => $reservedTotal, 'faulty_outputs' => $faultyTotal,
            'free_outputs' => $total - $occupied - $reservedTotal - $faultyTotal,
            'mapped_services' => count($services), 'active_services' => count(array_filter($services, fn (array $service): bool => $service['status'] === 'active')),
            'nodes' => $nodes, 'enclosures' => array_values($enclosures),
        ];
    }

    public static function uuid(mixed $value, string $path): string
    {
        if (! is_string($value) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value)) {
            self::invalid($path, 'must be a UUID');
        }

        return strtolower($value);
    }

    private static function serviceCounts(array $terminals, array $services): array
    {
        $mapped = array_intersect_key($services, $terminals);

        return [
            'descendant_terminals' => count($terminals), 'mapped_services' => count($mapped),
            'active_services' => count(array_filter($mapped, fn (array $service): bool => $service['status'] === 'active')),
        ];
    }

    private static function fields(array $value, array $required, array $optional, string $path): void
    {
        if (array_diff($required, array_keys($value)) || array_diff(array_keys($value), [...$required, ...$optional])) {
            self::invalid($path, 'has missing or unsupported fields');
        }
    }

    private static function object(mixed $value, string $path): void
    {
        if (! is_array($value) || array_is_list($value)) {
            self::invalid($path, 'must be an object');
        }
    }

    private static function items(mixed $value, int $minimum, int $maximum, string $path): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) < $minimum || count($value) > $maximum) {
            self::invalid($path, "must contain $minimum to $maximum items");
        }

        return $value;
    }

    public static function identifier(mixed $value, string $path): string
    {
        if (! is_string($value) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $value)) {
            self::invalid($path, 'must be a 1 to 64 character identifier');
        }

        return $value;
    }

    private static function reference(mixed $value, string $path): string
    {
        if (! is_string($value) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,63}$/D', $value)) {
            self::invalid($path, 'must be a 1 to 64 character inventory reference');
        }

        return $value;
    }

    private static function label(mixed $value, string $path): string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 100 || preg_match('/[\x00-\x1f\x7f]/u', $value)) {
            self::invalid($path, 'must be 1 to 100 characters without control characters');
        }

        return trim($value);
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

    private static function invalid(string $path, string $message): never
    {
        throw new InvalidArgumentException("$path $message.");
    }
}
