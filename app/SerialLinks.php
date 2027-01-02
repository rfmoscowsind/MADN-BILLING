<?php
namespace App;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use PDO;

final class SerialLinks
{
    public static function all(): array
    {
        return DB::table('qa_optical_links')->get()->keyBy('acs')->all();
    }

    public static function gpon(?string $acs,array $links): ?string
    {
        $acs=strtoupper(trim($acs??''));
        if (!$acs) return null;
        if (isset($links[$acs])) return $links[$acs]->gpon;
        foreach ($links as $link) if ($link->gpon===$acs) return null;
        return $acs;
    }

    public static function reverse(string $gpon): ?string
    {
        $links=self::all();
        foreach ($links as $a=>$l) if ($l->gpon===$gpon) return (string)$a;
        return isset($links[$gpon])?null:$gpon;
    }

    public static function options(): array
    {
        $db=new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
        $db->exec("SET statement_timeout='3s'");
        $out=[];
        foreach (Telemetry::currentOltRows($db) as $r) {
            $sn=strtoupper(trim($r['serial']??''));
            if ($sn && $r['counted'] && $r['reconciliation']==='observed')
                $out[$sn]=$r['olt'].' · '.$r['pon'].'/'.$r['onu'];
        }
        ksort($out);
        return $out;
    }

    public static function update(Request $r): array
    {
        abort_unless($r->user()?->is_admin,403);
        $in=$r->validate(['acs'=>'required|string|regex:/^[A-Z0-9_.:-]{4,64}$/',
            'gpon'=>'present|nullable|string|regex:/^[A-Z0-9_.:-]{4,64}$/',
            'version'=>'required|integer|min:0','confirmed'=>'accepted']);
        $a=$in['acs']; $g=$in['gpon'];
        if ($g!==null) abort_unless(isset(self::options()[$g]),422,'Serial GPON tidak unik atau data OLT kedaluwarsa.');
        $legacy=collect(GisAccount::directory())->pluck('serial')->filter()->all();
        return DB::transaction(function() use($a,$g,$in,$r,$legacy){
            DB::statement('LOCK TABLE qa_optical_links IN SHARE ROW EXCLUSIVE MODE');
            $existing=DB::table('qa_optical_links')->where('acs',$a)->first();
            abort_unless(($existing->version??0)===$in['version'],409,'Binding berubah. Muat ulang daftar.');
            $owners=DB::table('devices')->whereNotNull('bound_at')->whereRaw('upper(trim(serial))=?',[$a])->lockForUpdate()->get();
            abort_unless($owners->count()+count(array_keys($legacy,$a,true))===1,409,'Serial ACS belum terikat atau tidak unik.');
            if ($g && $a!==$g) {
                abort_if(in_array($g,$legacy,true)||DB::table('devices')->whereRaw('upper(trim(serial))=?',[$g])->exists()
                    ||DB::table('qa_optical_links')->where('acs',$g)->exists()
                    ||DB::table('qa_optical_links')->where('gpon',$g)->where('acs','<>',$a)->exists(),409,'GPON sudah terkait perangkat lain.');
            }
            abort_if(DB::table('qa_optical_links')->where('gpon',$a)->where('acs','<>',$a)->exists(),409,'Serial sudah dipakai perangkat lain.');
            $change=['gpon'=>$g,'version'=>$in['version']+1,'source'=>'admin','updated_at'=>now()];
            DB::table('qa_optical_links')->updateOrInsert(['acs'=>$a],$change);
            DB::table('qa_optical_history')->insert(['acs'=>$a,'previous'=>$existing?$existing->gpon:$a,'admin_id'=>$r->user()->id]+$change);
            return ['saved'=>true];
        });
    }
}
