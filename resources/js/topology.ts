export type Page<T> = { data: T[]; current_page: number; last_page: number; total: number };
export type NumericInput = number | '' | null;
export type EnclosureKind = 'olt' | 'odc' | 'odp' | 'customer' | 'joint';
export type TopologyEnclosure = { id: string; label: string; kind: EnclosureKind; latitude: number | null; longitude: number | null };
export type TopologyOutput = { port: string; ratio_percent?: number; state?: 'available' | 'reserved' | 'faulty' };
export type TopologyNode = {
    id: string; label: string; kind: 'root' | 'splitter' | 'terminal'; enclosure_id: string;
    splitter_type?: 'plc' | 'fbt'; outputs?: TopologyOutput[];
};
export type TopologyLink = {
    id: string; from: string; port: string; to: string; physical_length_m: number | null;
    geometry: { type: 'LineString'; coordinates: [number, number][] } | null;
};
export type TopologyAssignment = { terminal: string; subscription_id: string };
export type TopologyDocument = {
    name: string; olt_ref: string; pon_ref: string; root: string;
    enclosures: TopologyEnclosure[]; nodes: TopologyNode[]; links: TopologyLink[]; assignments: TopologyAssignment[];
};
export type EnclosureDraft = Omit<TopologyEnclosure, 'latitude' | 'longitude'> & { latitude: NumericInput; longitude: NumericInput };
export type LinkDraft = Omit<TopologyLink, 'physical_length_m' | 'geometry'> & {
    physical_length_m: NumericInput;
    geometry: { type: 'LineString'; coordinates: [NumericInput, NumericInput][] } | null;
};
export type TopologyDraft = Omit<TopologyDocument, 'enclosures' | 'links'> & { enclosures: EnclosureDraft[]; links: LinkDraft[] };
export type Capacity = {
    total_outputs: number; occupied_outputs: number; reserved_outputs: number; faulty_outputs: number; free_outputs: number;
    mapped_services: number; active_services: number;
};
export type NodeCapacity = Capacity & { node: string; descendant_terminals: number };
export type EnclosureCapacity = Capacity & { enclosure: string; descendant_terminals: number };
export type TopologySummary = {
    id: string; version: number; state: 'active' | 'archived'; name: string; olt_ref: string; pon_ref: string;
    created_at: string; updated_at: string;
};
export type TopologyService = { terminal: string; subscription_id: string; status: string; product_name: string; attention: null | 'inactive' };
export type TopologyDetail = TopologySummary & {
    document: TopologyDocument;
    capacity: Capacity & { nodes: NodeCapacity[]; enclosures: EnclosureCapacity[] };
    services: TopologyService[];
};
export type ServiceCandidate = { id: string; status: string; product_name: string; topology_id: string | null; terminal: string | null };
export type TopologyRevision = {
    version: number; state: 'active' | 'archived'; reason: string; actor_id: string | null;
    created_at: string; document: TopologyDocument;
};
export type OpticalTopologySeed = { key: string; name: string; root: string; nodes: TopologyNode[]; links: TopologyLink[] };
export type FieldStatus = 'normal' | 'fault' | 'los' | 'unknown';
export type FieldQuality = 'fresh' | 'stale' | 'invalid';
export type FieldApplicability = 'current' | 'identity_changed';
export type OpmMeasurement = { point: 'input' | 'output'; port: string | null; direction: 'downstream' | 'upstream'; wavelength_nm: number; received_dbm: number };
export type TopologyObservation = {
    id: string; topology_id: string; version: number; component_id: string; kind: 'status' | 'opm';
    source: 'manual_field_report'; status: FieldStatus | null; measurement: OpmMeasurement | null;
    observed_at: string; recorded_at: string; note: string | null; freshness: FieldQuality;
    applicability: FieldApplicability; excluded_service_count: number;
};
export type ObservationPage = { topology_id: string; version: number; as_of: string; freshness_seconds: number; items: TopologyObservation[]; next_cursor: string | null };
export type FieldStatusSummary = Pick<TopologyObservation, 'component_id' | 'status' | 'observed_at' | 'recorded_at' | 'freshness' | 'applicability'> & { observation_id: string };
export type TopologyIndication = {
    id: string; kind: 'reported_component_fault' | 'shared_path_indication' | 'terminal_report';
    component_id: string; enclosure_id: string; evidence_ids: string[];
    first_observed_at: string; last_observed_at: string;
    mapped_service_ids: string[]; reported_service_ids: string[]; normal_service_ids: string[]; unobserved_service_ids: string[];
    conclusion: 'indication';
};
export type TopologyCorrelation = {
    topology_id: string; version: number; as_of: string; source: 'manual_field_report'; freshness_seconds: number; coincidence_seconds: number;
    latest_statuses: FieldStatusSummary[]; candidates: TopologyIndication[]; candidate_count: number; candidates_truncated: boolean;
    counts: { mapped_services: number; reported_services: number; normal_services: number; unobserved_services: number; fresh_statuses: number; stale_statuses: number; inapplicable_statuses: number };
};

export type TelemetrySource = 'radius' | 'routeros';
export type TelemetrySignal = 'session_observed' | 'session_end_reported' | 'unknown';
export type TelemetryReason = 'session_observed' | 'session_end_reported' | 'inactive_service' | 'unbound_service'
    | 'missing_poll' | 'stale_poll' | 'incomplete_poll' | 'error_poll' | 'invalid_poll'
    | 'missing_session_evidence' | 'stale_session_evidence' | 'invalid_session_evidence'
    | 'pre_identity_evidence' | 'conflicting_session_evidence' | 'evidence_limit_exceeded';
export type TopologyTelemetryService = {
    component_id: string; subscription_id: string; binding_id: string | null; nas_id: string | null;
    signal: TelemetrySignal; quality: 'observed' | 'reported' | 'unknown' | 'conflict';
    reason: TelemetryReason; freshness: 'fresh' | 'stale' | 'missing' | 'invalid';
    applicability: 'current' | 'unbound' | 'inactive'; observed_at: string | null; received_at: string | null;
    evidence_id: string | null; terminate_cause: string | null;
};
export type TopologyTelemetryPoll = {
    nas_id: string; state: 'missing' | 'complete' | 'partial' | 'error';
    reason: '' | 'timeout' | 'unavailable' | 'invalid' | 'incomplete';
    freshness: 'missing' | 'fresh' | 'stale'; observation_status: 'observed' | 'unknown';
    observed_at: string | null; received_at: string | null; reported_rows: number | null;
};
export type TopologyTelemetryIndication = {
    id: string; kind: 'shared_session_end_indication' | 'terminal_session_end';
    component_id: string; enclosure_id: string; evidence_ids: string[];
    first_observed_at: string; last_observed_at: string;
    mapped_service_ids: string[]; reported_service_ids: string[]; observed_service_ids: string[]; unknown_service_ids: string[];
    conclusion: 'indication';
};
export type TopologyTelemetryCorrelation = {
    topology_id: string; version: number; as_of: string; source: TelemetrySource;
    freshness_seconds: number; coincidence_seconds: number;
    services: TopologyTelemetryService[]; polls: TopologyTelemetryPoll[]; candidates: TopologyTelemetryIndication[];
    candidate_count: number; candidates_truncated: boolean;
    counts: { mapped_services: number; active_services: number; queried_services: number; session_observed_services: number; session_end_reported_services: number; unknown_services: number };
};
export type NocTopologyMapping = {
    topology_id: string; version: number; topology_name: string; component_id: string; enclosure_id: string;
};
export type TopologyOpenRequest = NocTopologyMapping & {
    organization_id: number; nas_id: string; binding_id: string; subscription_id: string; source: TelemetrySource;
};

export const enclosureLabels: Record<EnclosureKind, string> = { olt: 'OLT', odc: 'ODC', odp: 'ODP', customer: 'Lokasi pelanggan', joint: 'Sambungan / joint' };
export const nodeLabels: Record<TopologyNode['kind'], string> = { root: 'PON', splitter: 'Splitter', terminal: 'Terminal' };

export function emptyTopology(): TopologyDraft {
    return {
        name: '', olt_ref: '', pon_ref: '', root: 'pon',
        enclosures: [{ id: 'olt', label: 'Lokasi OLT', kind: 'olt', latitude: null, longitude: null }],
        nodes: [{ id: 'pon', label: 'Port PON', kind: 'root', enclosure_id: 'olt' }],
        links: [], assignments: [],
    };
}

export function numeric(value: NumericInput | undefined): number | null {
    return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

export function point(enclosure: EnclosureDraft): [number, number] | null {
    const lat = numeric(enclosure.latitude); const lon = numeric(enclosure.longitude);
    return lat !== null && lon !== null && Math.abs(lat) <= 90 && Math.abs(lon) <= 180 ? [lon, lat] : null;
}

export function nodePorts(node: TopologyNode | undefined): string[] {
    return node?.kind === 'root' ? ['out'] : node?.kind === 'splitter' ? (node.outputs ?? []).map(output => output.port) : [];
}

export function topologyPayload(draft: TopologyDraft): TopologyDocument {
    function optionalNumber(value: NumericInput, label: string): number | null {
        if (value === '' || value === null) return null;
        if (typeof value !== 'number' || !Number.isFinite(value)) throw new Error('Periksa angka ' + label + '.');
        return value;
    }
    return {
        name: draft.name.trim(), olt_ref: draft.olt_ref.trim(), pon_ref: draft.pon_ref.trim(), root: draft.root,
        enclosures: draft.enclosures.map(enclosure => {
            const latitude = optionalNumber(enclosure.latitude, 'lintang ' + enclosure.label);
            const longitude = optionalNumber(enclosure.longitude, 'bujur ' + enclosure.label);
            if ((latitude === null) !== (longitude === null)) throw new Error('Isi lintang dan bujur bersama untuk ' + enclosure.label + ', atau kosongkan keduanya.');
            if (latitude !== null && longitude !== null && (Math.abs(latitude) > 90 || Math.abs(longitude) > 180)) throw new Error('Koordinat ' + enclosure.label + ' harus berada dalam rentang WGS84.');
            return { ...enclosure, label: enclosure.label.trim(), latitude, longitude };
        }),
        nodes: draft.nodes.map(node => {
            if (node.kind !== 'splitter') return { id: node.id, label: node.label.trim(), kind: node.kind, enclosure_id: node.enclosure_id };
            const outputs = node.outputs ?? [];
            if (node.splitter_type === 'fbt') {
                if (outputs.some(output => typeof output.ratio_percent !== 'number' || !Number.isFinite(output.ratio_percent) || output.ratio_percent <= 0)) {
                    throw new Error('Isi rasio positif untuk setiap output FBT ' + node.label + '.');
                }
                if (Math.abs(outputs.reduce((total, output) => total + output.ratio_percent!, 0) - 100) > 0.000001) throw new Error('Total rasio FBT ' + node.label + ' harus 100%.');
            }
            return {
                id: node.id, label: node.label.trim(), kind: node.kind, enclosure_id: node.enclosure_id,
                splitter_type: node.splitter_type,
                outputs: outputs.map(output => ({ port: output.port.trim(), ...(output.state && output.state !== 'available' ? { state: output.state } : {}),
                    ...(node.splitter_type === 'fbt' ? { ratio_percent: output.ratio_percent } : {}) })),
            };
        }),
        links: draft.links.map(link => ({
            id: link.id, from: link.from, port: link.port, to: link.to,
            physical_length_m: optionalNumber(link.physical_length_m, 'panjang kabel ' + link.id),
            geometry: link.geometry ? {
                type: 'LineString', coordinates: link.geometry.coordinates.map((coordinate, index): [number, number] => {
                    const lon = optionalNumber(coordinate[0], 'bujur titik ' + (index + 1));
                    const lat = optionalNumber(coordinate[1], 'lintang titik ' + (index + 1));
                    if (lon === null || lat === null) throw new Error('Lengkapi titik rute ' + (index + 1) + ' pada ' + link.id + '.');
                    if (Math.abs(lon) > 180 || Math.abs(lat) > 90) throw new Error('Koordinat titik rute ' + (index + 1) + ' pada ' + link.id + ' berada di luar rentang WGS84.');
                    return [lon, lat];
                }),
            } : null,
        })),
        assignments: draft.assignments.map(assignment => ({ ...assignment })),
    };
}

export function displayTopologyTime(value: string): string {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' }) + ' WIB';
}
