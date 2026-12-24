<?php

namespace App\Domain\Network;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Local DHCP/static adapter for an explicitly verified dedicated VLAN contract. */
final class RouterOsCircuit extends RouterOsTransport
{
    private const IN = 'madn-access-in';

    private const OUT = 'madn-access-out';

    private const ALLOW = 'madn-access-enabled';

    private const RESTRICT = 'madn-access-restricted';

    private const LIST = 'madn-access-circuits';

    public function apply(object $intent, object $mapping): void
    {
        $drops = $this->infrastructure($intent);
        $circuit = $this->config['circuit_access']['circuits'][$intent->circuit_id];
        if ($intent->desired_state !== 'enabled') {
            $this->writeGuards($intent, $circuit, $drops);
        }
        $queue = $this->queueFields($intent, $mapping);
        foreach ($this->rows('/queue/simple', ['.proplist' => 'name,target,disabled,comment']) as $row) {
            if (($row['disabled'] ?? 'false') === 'true') {
                continue;
            }
            if (($row['name'] ?? '') !== $queue['name'] && $this->targetOverlaps($row['target'] ?? '', $intent->ip_address) && ! $this->released($intent, $row)) {
                throw new RuntimeException('circuit_shaping_conflict');
            }
        }
        $this->owned('/queue/simple', ['name' => $queue['name']], $intent, 'queue', $queue);
        if ($intent->access_mode === 'ipoe_fixed') {
            $lease = $this->leaseFields($intent, $circuit);
            foreach ($this->rows('/ip/dhcp-server/lease', ['address' => $intent->ip_address]) as $row) {
                if (($row['mac-address'] ?? '') !== $lease['mac-address'] && ! $this->released($intent, $row)) {
                    throw new RuntimeException('circuit_address_conflict');
                }
            }
            $this->owned('/ip/dhcp-server/lease', ['server' => $circuit['dhcp_server'], 'mac-address' => $lease['mac-address']], $intent, 'lease', $lease);
        }
        if ($intent->desired_state === 'enabled') {
            $this->writeGuards($intent, $circuit, $drops);
        }
        $this->assertGuards($intent, $circuit);
    }

    public function online(object $intent): bool
    {
        $this->infrastructure($intent);
        $circuit = $this->config['circuit_access']['circuits'][$intent->circuit_id];
        $this->assertGuards($intent, $circuit);
        $mapping = DB::table('network_profile_mappings')->where('organization_id', $intent->organization_id)->where('id', $intent->mapping_id)->first();
        if (! $mapping) {
            throw new RuntimeException('missing_circuit_mapping');
        }
        $queue = $this->queueFields($intent, $mapping);
        $queues = $this->rows('/queue/simple', ['name' => $queue['name']]);
        if (count($queues) !== 1) {
            throw new RuntimeException('circuit_queue_observation_missing');
        }
        $this->matchFields($queues[0], $queue);
        if ($intent->access_mode === 'ipoe_fixed') {
            $rows = $this->rows('/ip/dhcp-server/lease', ['server' => $circuit['dhcp_server'], 'mac-address' => strtoupper($intent->mac_address)]);
            if (count($rows) === 1) {
                $this->matchFields($rows[0], $this->leaseFields($intent, $circuit));
            }

            return count($rows) === 1 && ($rows[0]['status'] ?? null) === 'bound' && ($rows[0]['active-address'] ?? null) === $intent->ip_address
                && strtolower($rows[0]['active-mac-address'] ?? '') === $intent->mac_address
                && ($rows[0]['active-server'] ?? null) === $circuit['dhcp_server']
                && ($rows[0]['comment'] ?? null) === $this->tag($intent, 'lease') && ($rows[0]['block-access'] ?? null) === 'false';
        }
        $rows = $this->rows('/ip/arp', ['interface' => $circuit['interface'], 'address' => $intent->ip_address]);

        return count($rows) === 1 && ($rows[0]['status'] ?? null) === 'reachable' && ($rows[0]['dynamic'] ?? null) === 'true'
            && strtolower($rows[0]['mac-address'] ?? '') === $intent->mac_address;
    }

    public function assertDisabled(object $intent): void
    {
        $this->infrastructure($intent);
        $circuit = $this->config['circuit_access']['circuits'][$intent->circuit_id];
        if ($intent->desired_state !== 'disabled') {
            throw new RuntimeException('circuit_not_disabled');
        }
        $this->assertGuards($intent, $circuit);
        $queue = $this->rows('/queue/simple', ['name' => 'madn-circuit-'.$intent->id]);
        if (count($queue) !== 1 || ($queue[0]['disabled'] ?? null) !== 'true' || ($queue[0]['comment'] ?? null) !== $this->tag($intent, 'queue')) {
            throw new RuntimeException('circuit_disabled_readback_failed');
        }
        if ($intent->access_mode === 'ipoe_fixed') {
            $lease = $this->rows('/ip/dhcp-server/lease', ['server' => $circuit['dhcp_server'], 'mac-address' => strtoupper($intent->mac_address)]);
            if (count($lease) !== 1 || ($lease[0]['block-access'] ?? null) !== 'true' || ($lease[0]['comment'] ?? null) !== $this->tag($intent, 'lease')
                || ! in_array($lease[0]['status'] ?? null, ['waiting', 'conflict', 'declined'], true)) {
                throw new RuntimeException('circuit_lease_still_active');
            }
        }
        foreach ($this->rows('/ip/arp', ['interface' => $circuit['interface'], 'address' => $intent->ip_address]) as $neighbor) {
            if (! in_array($neighbor['status'] ?? '', ['failed', 'incomplete'], true)) {
                throw new RuntimeException('circuit_neighbor_still_present');
            }
        }
    }

    private function infrastructure(object $intent): array
    {
        $this->assertDeviceEvidence($this->config['circuit_access']['evidence'] ?? []);
        $circuit = $this->config['circuit_access']['circuits'][$intent->circuit_id];
        $vlan = $this->rows('/interface/vlan', ['name' => $circuit['interface'], '.proplist' => 'name,interface,vlan-id,disabled']);
        if (count($vlan) !== 1 || ($vlan[0]['name'] ?? '') !== $circuit['interface'] || ($vlan[0]['interface'] ?? '') !== $circuit['parent_interface']
            || ($vlan[0]['vlan-id'] ?? '') !== (string) $circuit['vlan_id'] || ($vlan[0]['disabled'] ?? null) !== 'false'
            || $this->rows('/interface/bridge/port', ['interface' => $circuit['interface']]) !== []) {
            throw new RuntimeException('circuit_vlan_contract_changed');
        }
        $gateway = $circuit['gateway'].'/'.explode('/', $circuit['network'])[1];
        $addresses = $this->rows('/ip/address', ['interface' => $circuit['interface'], '.proplist' => 'address,interface,disabled,dynamic,invalid']);
        if (count($addresses) !== 1 || ($addresses[0]['address'] ?? '') !== $gateway
            || ($addresses[0]['interface'] ?? '') !== $circuit['interface'] || ($addresses[0]['disabled'] ?? null) !== 'false'
            || ($addresses[0]['dynamic'] ?? 'false') !== 'false' || ($addresses[0]['invalid'] ?? 'false') !== 'false') {
            throw new RuntimeException('circuit_gateway_contract_changed');
        }
        $members = $this->rows('/interface/list/member', ['list' => self::LIST, 'interface' => $circuit['interface']]);
        if (count($members) !== 1 || ($members[0]['list'] ?? '') !== self::LIST || ($members[0]['interface'] ?? '') !== $circuit['interface']
            || ($members[0]['disabled'] ?? 'false') !== 'false' || ($members[0]['dynamic'] ?? 'false') !== 'false') {
            throw new RuntimeException('circuit_guard_membership_changed');
        }
        $prefix = [
            ['chain' => 'forward', 'action' => 'jump', 'in-interface-list' => self::LIST, 'jump-target' => self::IN, 'comment' => 'madn-infrastructure:access-in'],
            ['chain' => 'forward', 'action' => 'jump', 'out-interface-list' => self::LIST, 'jump-target' => self::OUT, 'comment' => 'madn-infrastructure:access-out'],
        ];
        $forward = $this->rows('/ip/firewall/filter', ['chain' => 'forward']);
        $this->exactRules(array_slice($forward, 0, 2), $prefix);
        foreach ($forward as $rule) {
            if (($rule['action'] ?? '') === 'fasttrack-connection' && ($rule['disabled'] ?? 'false') !== 'true') {
                throw new RuntimeException('circuit_fasttrack_incompatible');
            }
        }
        $ipv6 = [
            ['chain' => 'forward', 'action' => 'drop', 'in-interface-list' => self::LIST, 'comment' => 'madn-infrastructure:access-ipv6-in'],
            ['chain' => 'forward', 'action' => 'drop', 'out-interface-list' => self::LIST, 'comment' => 'madn-infrastructure:access-ipv6-out'],
        ];
        $this->exactRules(array_slice($this->rows('/ipv6/firewall/filter', ['chain' => 'forward']), 0, 2), $ipv6);
        $this->exactRules($this->rows('/ip/firewall/filter', ['chain' => self::ALLOW]), [
            ['chain' => self::ALLOW, 'action' => 'return', 'comment' => 'madn-infrastructure:enabled'],
        ]);
        $restricted = [];
        foreach ($this->config['circuit_access']['support_endpoints'] as $i => $endpoint) {
            foreach (['dst', 'src'] as $direction) {
                $restricted[] = ['chain' => self::RESTRICT, 'action' => 'return', $direction.'-address' => $endpoint['address'].'/32',
                    'protocol' => $endpoint['protocol'], $direction.'-port' => (string) $endpoint['port'], 'comment' => 'madn-infrastructure:support-'.$i.'-'.$direction];
            }
        }
        $restricted[] = ['chain' => self::RESTRICT, 'action' => 'drop', 'comment' => 'madn-infrastructure:support-drop'];
        $this->exactRules($this->rows('/ip/firewall/filter', ['chain' => self::RESTRICT]), $restricted);
        $drops = [];
        foreach (['in' => self::IN, 'out' => self::OUT] as $direction => $chain) {
            $rows = $this->rows('/ip/firewall/filter', ['chain' => $chain]);
            $drop = array_pop($rows);
            $this->exactRules($drop ? [$drop] : [], [['chain' => $chain, 'action' => 'drop', 'comment' => 'madn-infrastructure:'.$direction.'-drop']]);
            foreach ($rows as $row) {
                if (! preg_match('/^madn-circuit:([0-9a-f-]{36}):v([1-9][0-9]*):'.$direction.'$/D', $row['comment'] ?? '', $parts)) {
                    throw new RuntimeException('circuit_guard_contains_external_rules');
                }
                $owned = DB::table('network_intents')->where('organization_id', $intent->organization_id)->where('nas_id', $intent->nas_id)->where('id', $parts[1])->first();
                $knownCircuit = $owned ? ($this->config['circuit_access']['circuits'][$owned->circuit_id] ?? null) : null;
                if (! $owned || ! $knownCircuit || (int) $parts[2] > $owned->version) {
                    throw new RuntimeException('circuit_guard_owner_missing');
                }
                $state = (int) $parts[2] === $owned->applied_version ? $owned->applied_state : $owned->desired_state;
                $expected = $this->guard($owned, $knownCircuit, $direction, $state);
                $expected['comment'] = $row['comment'];
                $this->exactRules([$row], [$expected]);
            }
            $drops[$direction] = $drop['.id'];
        }
        if ($intent->access_mode === 'ipoe_fixed') {
            $server = $this->rows('/ip/dhcp-server', ['name' => $circuit['dhcp_server'], '.proplist' => 'name,interface,address-pool,disabled,use-radius']);
            if (count($server) !== 1 || ($server[0]['name'] ?? '') !== $circuit['dhcp_server'] || ($server[0]['interface'] ?? '') !== $circuit['interface']
                || ($server[0]['address-pool'] ?? '') !== 'static-only' || ($server[0]['disabled'] ?? null) !== 'false'
                || ! in_array($server[0]['use-radius'] ?? null, ['false', 'no'], true)) {
                throw new RuntimeException('circuit_dhcp_contract_changed');
            }
            $networks = $this->rows('/ip/dhcp-server/network', ['address' => $circuit['network'], '.proplist' => 'address,gateway']);
            if (count($networks) !== 1 || ($networks[0]['address'] ?? '') !== $circuit['network']
                || ($networks[0]['gateway'] ?? '') !== $circuit['gateway']) {
                throw new RuntimeException('circuit_dhcp_gateway_changed');
            }
        }

        return $drops;
    }

    private function guard(object $intent, array $circuit, string $direction, ?string $state = null): array
    {
        $state ??= $intent->desired_state;

        return ['chain' => $direction === 'in' ? self::IN : self::OUT, 'action' => 'jump',
            $direction.'-interface' => $circuit['interface'], ($direction === 'in' ? 'src' : 'dst').'-address' => $intent->ip_address.'/32',
            ...($direction === 'in' ? ['src-mac-address' => strtoupper($intent->mac_address)] : []),
            'jump-target' => $state === 'restricted' ? self::RESTRICT : self::ALLOW,
            'disabled' => $state === 'disabled' ? 'true' : 'false', 'comment' => $this->tag($intent, $direction)];
    }

    private function queueFields(object $intent, object $mapping): array
    {
        $terms = DB::table('product_revisions')->where('organization_id', $intent->organization_id)->where('product_id', $mapping->product_id)
            ->where('revision', $mapping->product_revision)->first();
        if (! $terms || $terms->access_type !== ($intent->access_mode === 'ipoe_fixed' ? 'ipoe' : 'static')) {
            throw new RuntimeException('circuit_mapping_incompatible');
        }

        return ['name' => 'madn-circuit-'.$intent->id, 'target' => $intent->ip_address.'/32',
            'max-limit' => ($terms->upload_kbps * 1000).'/'.($terms->download_kbps * 1000), 'parent' => 'none',
            'disabled' => $intent->desired_state === 'disabled' ? 'true' : 'false', 'comment' => $this->tag($intent, 'queue')];
    }

    private function leaseFields(object $intent, array $circuit): array
    {
        return ['server' => $circuit['dhcp_server'], 'address' => $intent->ip_address, 'mac-address' => strtoupper($intent->mac_address),
            'use-src-mac' => 'true', 'client-id' => '', 'rate-limit' => '', 'disabled' => 'false',
            'block-access' => $intent->desired_state === 'disabled' ? 'true' : 'false', 'comment' => $this->tag($intent, 'lease')];
    }

    private function writeGuards(object $intent, array $circuit, array $drops): void
    {
        foreach (['in', 'out'] as $direction) {
            $fields = $this->guard($intent, $circuit, $direction);
            $this->owned('/ip/firewall/filter', ['chain' => $fields['chain']], $intent, $direction, $fields, $drops[$direction]);
        }
    }

    private function assertGuards(object $intent, array $circuit): void
    {
        foreach (['in', 'out'] as $direction) {
            $fields = $this->guard($intent, $circuit, $direction);
            $actual = array_values(array_filter($this->rows('/ip/firewall/filter', ['chain' => $fields['chain']]),
                fn ($row) => ($row['comment'] ?? '') === $this->tag($intent, $direction)));
            $this->exactRules($actual, [$fields]);
        }
    }

    private function owned(string $path, array $query, object $intent, string $kind, array $fields, ?string $before = null): void
    {
        $rows = $this->rows($path, $query);
        if ($path === '/ip/firewall/filter') {
            $rows = array_values(array_filter($rows, fn ($row) => str_starts_with($row['comment'] ?? '', 'madn-circuit:'.$intent->id.':') && str_ends_with($row['comment'], ':'.$kind)));
        }
        if (count($rows) > 1) {
            throw new RuntimeException('circuit_projection_not_unique');
        }
        if ($rows) {
            $old = $rows[0];
            if (! preg_match('/^madn-circuit:'.preg_quote($intent->id, '/').':v([1-9][0-9]*):'.$kind.'$/D', $old['comment'] ?? '', $match)
                || (int) $match[1] > $intent->version || ! preg_match('/^\*[0-9A-Fa-f]+$/D', $old['.id'] ?? '')) {
                throw new RuntimeException('circuit_projection_not_owned');
            }
            if ((int) $match[1] === $intent->version) {
                $this->matchFields($old, $fields);

                return;
            }
            $response = $this->client()->patch($path.'/'.$old['.id'], $fields);
        } else {
            if (($intent->applied_version ?? 0) === $intent->version) {
                throw new RuntimeException('circuit_projection_missing');
            }
            $response = $this->client()->put($path, [...$fields, ...($before ? ['place-before' => $before] : [])]);
        }
        if (! $response->successful()) {
            throw new RuntimeException('circuit_write_failed');
        }
        $read = array_values(array_filter($this->rows($path, $query), fn ($row) => ($row['comment'] ?? '') === $fields['comment']));
        if (count($read) !== 1) {
            throw new RuntimeException('circuit_readback_missing');
        }
        $this->matchFields($read[0], $fields);
    }

    private function matchFields(array $actual, array $fields): void
    {
        foreach ($fields as $key => $value) {
            $current = $actual[$key] ?? '';
            if ($key === 'target' && filter_var($current, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $current .= '/32';
            }
            if ($key === 'max-limit') {
                $current = ManagedNetworkProfiles::rate($current);
            }
            if ($current !== $value) {
                throw new RuntimeException('circuit_readback_changed');
            }
        }
    }

    private function exactRules(array $actual, array $expected): void
    {
        if (count($actual) !== count($expected)) {
            throw new RuntimeException('circuit_infrastructure_missing');
        }
        foreach ($actual as $i => $rule) {
            if (! preg_match('/^\*[0-9A-Fa-f]+$/D', $rule['.id'] ?? '')
                || $this->normalized($rule) !== $this->normalized($expected[$i])) {
                throw new RuntimeException('circuit_infrastructure_changed');
            }
        }
    }

    private function normalized(array $rule): array
    {
        foreach (['.id', 'bytes', 'packets'] as $key) {
            unset($rule[$key]);
        }
        foreach ($rule as $key => $value) {
            if (in_array($key, ['src-address', 'dst-address'], true) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $rule[$key] = $value.'/32';
            }
            if ($value === '' || ($value === 'false' && in_array($key, ['dynamic', 'invalid', 'disabled', 'log'], true))) {
                unset($rule[$key]);
            }
        }
        ksort($rule);

        return $rule;
    }

    private function targetOverlaps(string $target, string $address): bool
    {
        foreach (explode(',', $target) as $range) {
            [$network, $bits] = array_pad(explode('/', trim($range), 2), 2, '32');
            if (! filter_var($network, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! ctype_digit($bits) || (int) $bits > 32) {
                // An interface-wide or unsupported shaper is not proven disjoint.
                return true;
            }
            $mask = (int) $bits === 0 ? 0 : (0xFFFFFFFF << (32 - (int) $bits));
            if ((ip2long($address) & $mask) === (ip2long($network) & $mask)) {
                return true;
            }
        }

        return false;
    }

    private function released(object $intent, array $row): bool
    {
        if (! preg_match('/^madn-circuit:([0-9a-f-]{36}):v([1-9][0-9]*):(queue|lease)$/D', $row['comment'] ?? '', $match)
            || (($row['disabled'] ?? '') !== 'true' && ($row['block-access'] ?? '') !== 'true')) {
            return false;
        }

        return DB::table('network_intents')->where('organization_id', $intent->organization_id)->where('nas_id', $intent->nas_id)
            ->where('id', $match[1])->where('version', (int) $match[2])->where('ip_address', $intent->ip_address)
            ->whereNotNull('released_at')->whereNotNull('release_reference')->where('applied_state', 'disabled')->exists();
    }

    private function tag(object $intent, string $kind): string
    {
        return 'madn-circuit:'.$intent->id.':v'.$intent->version.':'.$kind;
    }
}
