<?php

use App\Telemetry;

require dirname(__DIR__).'/app/Telemetry.php';

final class SyntheticOpticalStatement extends PDOStatement
{
    public function __construct(private array $rows, private ?Closure $capture = null) {}

    public function execute(?array $params = null): bool
    {
        if ($this->capture !== null) {
            ($this->capture)($params);
        }

        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

final class SyntheticOpticalPdo extends PDO
{
    public string $sql = '';

    public ?array $params = null;

    public function __construct(private array $rows, private bool $fail = false) {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->sql = $query;
        if ($this->fail) {
            throw new RuntimeException('synthetic query failure');
        }

        return new SyntheticOpticalStatement($this->rows, function (?array $params): void {
            $this->params = $params;
        });
    }
}

function opticalCheck(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$now = new DateTimeImmutable('2026-12-31T12:00:00+00:00');
$at = fn (string $offset): string => $now->modify($offset)->format('Y-m-d H:i:sP');
$gis = [
    ['id' => 1, 'serial' => "\t \nABCD-1234\r\v\f "],
    ['id' => 2, 'serial' => 'STALE1234'],
    ['id' => 3, 'serial' => 'NULLRX12'],
    ['id' => 4, 'serial' => 'ZERORX12'],
    ['id' => 5, 'serial' => 'BADQUAL1'],
    ['id' => 6, 'serial' => 'DUPOLT01'],
    ['id' => 7, 'serial' => 'MAPDUP01'],
    ['id' => 8, 'serial' => ' mapdup01 '],
    ['id' => 9, 'serial' => 'MULTI001'],
    ['id' => 9, 'serial' => 'MULTI002'],
    ['id' => 10, 'serial' => 'FUTURE01'],
    ['id' => 11, 'serial' => 'LOWRX001'],
    ['id' => 12, 'serial' => 'TIEDONU1'],
    ['id' => 13, 'serial' => 'MISSINGTIME'],
    ['id' => 14, 'serial' => null],
];
$latest = [
    ['serial' => 'ABCD-1234', 'quality' => 'ok', 'rx_onu_dbm' => -22.5, 'sampled_at' => $at('-5 minutes')],
    ['serial' => 'STALE1234', 'quality' => 'ok', 'rx_onu_dbm' => -20.0, 'sampled_at' => $at('-16 minutes')],
    ['serial' => 'NULLRX12', 'quality' => 'ok', 'rx_onu_dbm' => null, 'sampled_at' => $at('-1 minute')],
    ['serial' => 'ZERORX12', 'quality' => 'ok', 'rx_onu_dbm' => 0, 'sampled_at' => $at('-1 minute')],
    ['serial' => 'BADQUAL1', 'quality' => 'bad', 'rx_onu_dbm' => -20.0, 'sampled_at' => $at('-1 minute')],
    ['serial' => 'DUPOLT01', 'quality' => 'ok', 'rx_onu_dbm' => -20.0, 'sampled_at' => $at('-1 minute')],
    ['serial' => ' dupolt01 ', 'quality' => 'ok', 'rx_onu_dbm' => -21.0, 'sampled_at' => $at('-2 minutes')],
    ['serial' => 'MAPDUP01', 'quality' => 'ok', 'rx_onu_dbm' => -18.0, 'sampled_at' => $at('-1 minute')],
    ['serial' => 'MULTI001', 'quality' => 'ok', 'rx_onu_dbm' => -18.0, 'sampled_at' => $at('-1 minute')],
    ['serial' => 'MULTI002', 'quality' => 'ok', 'rx_onu_dbm' => -19.0, 'sampled_at' => $at('-1 minute')],
    ['serial' => 'FUTURE01', 'quality' => 'ok', 'rx_onu_dbm' => -20.0, 'sampled_at' => $at('+1 minute')],
    ['serial' => 'LOWRX001', 'quality' => 'ok', 'rx_onu_dbm' => -41.0, 'sampled_at' => $at('-1 minute')],
    ['serial' => 'MISSINGTIME', 'quality' => 'ok', 'rx_onu_dbm' => -20.0, 'sampled_at' => null],
    ['serial' => 'TIEDONU1', 'quality' => 'ok', 'rx_onu_dbm' => -20.0, 'sampled_at' => $at('-1 minute')],
    ['serial' => 'TIEDONU1', 'quality' => 'ok', 'rx_onu_dbm' => -20.2, 'sampled_at' => $at('-1 minute')],
];
$db = new SyntheticOpticalPdo($latest);
$actual = Telemetry::opticalRx($db, $gis, $now);
opticalCheck(($actual[1]['rx'] ?? null) === -22.5, 'Fresh normalized serial did not resolve.');
opticalCheck(($actual[1]['sampled_at'] ?? null) === $at('-5 minutes'), 'Sample timestamp was not returned.');
foreach ([2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14] as $id) {
    opticalCheck(! isset($actual[$id]), 'Stale/null/invalid/ambiguous sample unexpectedly resolved for point '.$id.'.');
}
opticalCheck(str_contains($db->sql, 'DENSE_RANK()')
    && str_contains($db->sql, 'PARTITION BY olt_id, pon_id, onu_id')
    && strpos($db->sql, "WHERE sampled_at >= now()-interval '15 minutes'") > strpos($db->sql, 'FROM olt_samples')
    && strpos($db->sql, "WHERE sampled_at >= now()-interval '15 minutes'") < strpos($db->sql, '), latest AS')
    && str_contains($db->sql, 'latest_count = 1')
    && strpos($db->sql, 'WHERE newest = 1') < strpos($db->sql, 'WHERE latest_count = 1'),
    'SQL does not rank latest per ONU before filtering serials.');
opticalCheck(! str_contains($db->sql, 'quality =') && ! str_contains($db->sql, 'rx_onu_dbm <>')
    && ! str_contains($db->sql, 'sampled_at > now()')
    && ! str_contains($db->sql, 'sampled_at <= now()')
    && str_contains($db->sql, 'btrim(serial, E'), 'Qualification or ASCII-whitespace filter ran before or changed latest telemetry selection.');
opticalCheck(! str_contains(json_encode($actual, JSON_THROW_ON_ERROR), 'ABCD-1234'), 'Serial leaked into response.');
opticalCheck(is_array($db->params) && in_array('ABCD-1234', $db->params, true)
    && count(array_unique($db->params)) === count($db->params)
    && count(array_filter($db->params, 'is_string')) === count($db->params),
    'Query did not bind unique normalized serial values.');

$failedClosed = [];
$failedClosed = Telemetry::opticalRx(new SyntheticOpticalPdo([], true), $gis, $now);
opticalCheck($failedClosed === [], 'Query failure did not fail closed to null results.');
echo "PASS fresh exact-normalized match returns RX and sample time without serial\n";
echo "PASS stale, null, zero, implausible, bad-quality, future and duplicate cases remain null\n";
echo "PASS duplicate map identities, multiple devices per point and tied latest rows are rejected\n";
echo "PASS SQL ranks latest per OLT/PON/ONU before filtering; query failures fail closed\n";

if (in_array('--postgres', $argv, true)) {
    $pg = new PDO('pgsql:host=/var/run/postgresql;dbname=madn_m0_1_qa_restore_m0a_20261231T051448Z_189558', 'madnqa', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $identity = $pg->query("SELECT current_database() AS database, current_user AS username, inet_server_addr() AS address, inet_server_port() AS port, pg_is_in_recovery() AS recovery")->fetch(PDO::FETCH_ASSOC);
    opticalCheck(($identity['database'] ?? null) === 'madn_m0_1_qa_restore_m0a_20261231T051448Z_189558' && ($identity['username'] ?? null) === 'madnqa' && ($identity['address'] ?? null) === null && ($identity['port'] ?? null) === null && in_array($identity['recovery'] ?? null, [false, 0, '0', 'f'], true), 'PostgreSQL identity is not approved local scratch socket/database.');
    $pg->beginTransaction();
    try {
        $pg->exec("CREATE TEMP TABLE olt_samples (olt_id text, pon_id integer, onu_id integer, serial text, quality text, rx_onu_dbm double precision, sampled_at timestamptz, status text DEFAULT 'online', optical_sampled_at timestamptz) ON COMMIT DROP");
        $ins = $pg->prepare("INSERT INTO olt_samples (olt_id,pon_id,onu_id,serial,quality,rx_onu_dbm,sampled_at) VALUES ('OLT-QA',1,?,?,?, ?, now() + CAST(? AS integer) * interval '1 second')");
        $add = static function(int $onu,string $serial,string $quality,?float $rx,int $sec) use($ins): void {$ins->execute([$onu,$serial,$quality,$rx,$sec]);};
        $add(201, " \v\tabcd-1234\f\r\n", 'ok', -22.5, -60);
        $add(202, 'BADNEWER1', 'ok', -20.0, -120); $add(202, 'BADNEWER1', 'bad', -21.0, -30);
        $add(203, 'STALE1234', 'ok', -20.0, -960);
        $add(204, 'FUTURE001', 'ok', -20.0, -60); $add(204, 'FUTURE001', 'ok', -19.0, 60);
        $add(205, 'TIEDONU1', 'ok', -20.0, -40); $add(205, 'TIEDONU1', 'ok', -20.2, -40);
        $got = Telemetry::opticalRx($pg, [['id'=>201,'serial'=>"\t \nABCD-1234\r\v\f "],['id'=>202,'serial'=>'BADNEWER1'],['id'=>203,'serial'=>'STALE1234'],['id'=>204,'serial'=>'FUTURE001'],['id'=>205,'serial'=>'TIEDONU1']]);
        opticalCheck(($got[201]['rx'] ?? null) === -22.5, 'Real SQL query failed ASCII-whitespace normalization.');
        foreach ([202,203,204,205] as $id) opticalCheck(!isset($got[$id]), 'Real SQL did not reject expected invalid/stale/future/tied sample '.$id.'.');
        echo "PASS PostgreSQL real query: ASCII whitespace, newer-invalid, stale, future-latest, tied rows\n";
    } finally { if ($pg->inTransaction()) $pg->rollBack(); }
}
