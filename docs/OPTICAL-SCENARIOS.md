# Optical budget scenarios — M3.3 calculator slice

The scenario calculator evaluates a caller-supplied passive fiber tree without changing network equipment or stored topology. It covers the calculation portion of PRD R06. It is not the complete GIS, asset/port inventory, live optical monitoring or incident-correlation module.

## API and ownership

`POST /api/v1/organizations/{organization}/network/optical/calculate` requires the existing valid browser session, CSRF protection and organization `network.read` permission. A caller outside the organization receives 404; an organization member without permission receives 403. The request is an `application/json` scenario, without query parameters. The result is `{data: {...}}` with no-store caching. The route is limited to 30 requests per minute within the application's existing limits.

No NAS, customer, OLT or other live object is looked up from scenario IDs. IDs belong only to the submitted calculation. There is no persistence, provisioning outbox event, AAA projection or equipment operation. Saving a comparison in the browser does not save or modify the live topology.

The raw body limit is 262,144 bytes, JSON nesting limit 64. Oversized bodies return 413; invalid JSON, non-object bodies, wrong content type, query parameters and invalid scenarios return 422 with `error.fields.scenario`. Unknown scenario/node/port/link fields are rejected instead of silently ignored.

## Scenario contract

Each request defines **one direction and one wavelength**. Build a separate scenario with the relevant transmitter, receiver limits and loss values for another direction or wavelength; no calibration is automatically copied or interpolated.

| Field | Requirement |
| --- | --- |
| `wavelength_nm` | Integer 400–2000; a calculation label, not a supported-hardware claim |
| `direction` | `downstream` or `upstream` |
| `tx_dbm` | Explicit transmitter power, finite number −100 to +50 dBm |
| `receiver_min_dbm`, `receiver_max_dbm` | Explicit sensitivity and overload bounds in the same numeric range; minimum must be below maximum |
| `required_margin_db` | Explicit reserve, 0–50 dB; no automatic margin or optical-power penalty is assumed |
| `root` | ID of the single root node |
| `nodes` | 2–256 root, splitter or terminal nodes |
| `links` | 1–512 directed physical links, at most 64 hops on a root-to-terminal path |
| `measurements` | Optional list of at most 256 `{terminal, received_dbm}` manual receiver readings; omit when unavailable, do not send null or substitute zero |

Numeric strings, booleans, nulls, infinities and NaN are not numbers in this contract. Node IDs and output port IDs contain 1–64 ASCII letters, digits, `_`, `.` or `-`, starting with a letter or digit. IDs are local, case-sensitive labels.

A root node has `{id, kind: "root"}` and the single output `out`. A terminal has `{id, kind: "terminal"}` and no outputs. A splitter has `{id, kind: "splitter", splitter_type: "plc"|"fbt", outputs: [...]}`. Each splitter has 2–128 named outputs, including spare outputs:

- **PLC:** equal `1:N`, where N is the output count. Do not supply `ratio_percent`.
- **FBT:** every output requires `ratio_percent` from 0.000001 to 100. All outputs must total 100, within 0.000001 percentage point. Unequal and multi-output ratios are accepted; this does not certify that a matching commercial component exists.
- Every output requires exactly one of `excess_loss_db` or `insertion_loss_db`, each 0–100 dB. Explicit zero is permitted. Missing loss values are not replaced with typical hardware values.

A link has `{from, port, to, loss_db}`. Its explicit 0–100 dB loss can include cable, connectors, splices or other passive losses represented by that link. Include each physical loss once. One output cannot feed two links, and a node cannot have two parents. Links must form one connected rooted tree, without cycles or unknown nodes/ports. At least one terminal is required. Unconnected output ports remain visible as spare ports; disconnected nodes are rejected. Multi-input splitters, optical rings and general DAGs are outside this model.

## Losses, direction and measured values

For a fractional power ratio `r`, the ideal split loss is `−10 log10(r)` dB. In the theoretical mode the calculator adds the supplied excess loss. In the specified mode `insertion_loss_db` is the **complete path-through-port loss** and replaces the ideal-plus-excess calculation. It is never added to ideal loss again. The nominal ratio and ideal loss remain in the result for comparison. Specified insertion values are operator inputs; the calculator does not verify vendor data, measurement quality or physical feasibility of those specifications.

Total path loss is the sum of its selected output losses and link losses. Estimated receiver power is `tx_dbm − total_loss_db`. These definitions follow the distinction between split, excess and measured insertion loss in the [FOA passive-device testing reference](https://www.thefoa.org/tech/ref/testing/test/couplers.html). That reference also explains why testing needs the correct wavelength and why reverse-direction loss should not be assumed identical for every device.

The physical tree is always described from root to terminals. Downstream evaluates root transmitter to terminal receiver. Upstream reverses each branch's hop order and evaluates that terminal's transmitter to the root receiver. The request's transmitter value applies independently to each terminal branch; upstream powers are not added together. All supplied losses apply to the declared direction and wavelength. Using ratio-plus-excess upstream is a theoretical model, not evidence of hardware symmetry.

Receiver assessments distinguish `below_sensitivity`, `overload`, `margin_low`, and `within_budget`. Sensitivity margin is estimated receive power minus the minimum threshold; overload headroom is the maximum threshold minus receive power. Remaining margin subtracts the caller's required reserve. Limits are inclusive, with a tiny numerical tolerance for arithmetic. A calculated budget does not prove link operation. [Nokia's optical power budget paper](https://onestore.nokia.com/asset/i/214068/) describes loss accumulation, wavelength differences, sensitivity/overload limits and explicit reserves; this calculator supplies no optical-class or vendor defaults.

Manual OPM measurements are attached to a terminal branch and refer to that branch's receiver in the selected direction. Thus a downstream reading is at the terminal, while an upstream reading is at the root for that terminal's transmitted signal. The result keeps the estimate and measurement separate:

- `delta_db = measured − estimated`.
- `unexplained_loss_db = estimated − measured`; a negative value means the reading is stronger than the estimate.
- The measured reading gets its own receiver-margin and status assessment.

Neither delta establishes a cable fault or its location. Wavelength, launch conditions, connector references, measurement uncertainty and input accuracy may differ. Missing measurements stay null; a submitted 0 dBm is a known zero-dBm measurement. Passive nodes do not acquire live measurements through this calculation.

## Result contract

The result echoes the declared wavelength, direction, root, transmitter and receiver settings. `model` is `theoretical`, `specified` or `mixed`, according to the configured splitter loss bases; a tree without splitters uses `specified` for its supplied link losses.

`paths` is sorted by terminal ID. Each path includes `terminal`, `transmitter`, `receiver`, ordered `hops`, `link_loss_db`, `split_loss_db`, `total_loss_db`, `estimated_rx_dbm`, `receiver_margin_db`, `overload_headroom_db`, `remaining_margin_db`, `status` and nullable `measurement`. A hop exposes traversal `from`/`to`, physical `output_node`/`output_port`, its two losses, `loss_basis`, nominal `ratio_percent`, `ideal_split_loss_db`, cumulative loss and estimated power after that hop. Output-port references retain their physical-tree identity when upstream traversal reverses.

`unused_ports` lists `{node, port}`. Calculations retain floating-point precision internally and round displayed numeric results to six decimal places. The original scenario is not mutated, so independent alternatives can be compared.

## Synthetic example

This example uses explicitly supplied losses, not recommended hardware defaults:

```json
{
  "wavelength_nm": 1490,
  "direction": "downstream",
  "tx_dbm": 8,
  "receiver_min_dbm": -28,
  "receiver_max_dbm": -8,
  "required_margin_db": 3,
  "root": "olt",
  "nodes": [
    {"id": "olt", "kind": "root"},
    {"id": "plc", "kind": "splitter", "splitter_type": "plc", "outputs": [
      {"port": "p1", "insertion_loss_db": 7},
      {"port": "p2", "insertion_loss_db": 7},
      {"port": "p3", "insertion_loss_db": 7},
      {"port": "p4", "insertion_loss_db": 7}
    ]},
    {"id": "tap", "kind": "splitter", "splitter_type": "fbt", "outputs": [
      {"port": "p20", "ratio_percent": 20, "insertion_loss_db": 8},
      {"port": "p80", "ratio_percent": 80, "insertion_loss_db": 1.5}
    ]},
    {"id": "onu", "kind": "terminal"}
  ],
  "links": [
    {"from": "olt", "port": "out", "to": "plc", "loss_db": 0},
    {"from": "plc", "port": "p1", "to": "tap", "loss_db": 0},
    {"from": "tap", "port": "p80", "to": "onu", "loss_db": 8.3}
  ],
  "measurements": [{"terminal": "onu", "received_dbm": -8.8}]
}
```

The selected branch has 7 + 1.5 = 8.5 dB splitter loss, 8.3 dB link loss and 16.8 dB total loss. Estimated receive power is −8.8 dBm. The supplied OPM reading gives zero delta, with four spare splitter ports. This numerical agreement does not verify a real device or measurement.

## Verification and remaining scope

`OpticalBudgetTest` covers ideal PLC/FBT cascades, specified insertion without double counting, separate upstream settings, receiver boundaries, OPM deltas including zero, scenario independence, ratio/type bounds, graph constraints, node limits and excessive depth. `OpticalApiTest` covers session/permission/org boundaries, body limits and malformed data, known results, and absence of business writes or outbound HTTP. Run them only in the authorized isolated LXC; record actual results for the exact commit. This document alone does not assert that a test run passed.

Still separate: geographic coordinates/maps, persistent topology and occupancy, OLT/PON/ONU correlation, measured directional calibration, multi-input/mesh graphs, branch-specific transmitter/receiver parameters within one request, intermediate-point OPM attachment, live incidents and actual field acceptance. Alternative scenarios must remain independent of live topology until an explicitly approved workflow exists.

For upstream hop details, intermediate power is referenced to the destination splitter common-port side after the link and that splitter loss. The physical output identifiers remain attached to their original splitter ports.

Combined application, browser and transport verification is recorded in [M3-ACCEPTANCE.md](M3-ACCEPTANCE.md). Live-device and broader roadmap limits remain as described above.
