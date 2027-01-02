<?php
namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;
use PDO;

final class Workspace {
public static function handle(Request $r,string $action){

 $u=$r->user();
 $admin=(bool)$u->is_admin;
 $uid=$u->id;
 $scope=fn($q)=>$q->when(!$admin,fn($q)=>$q->where('user_id',$uid));
 $image=static function()use($r){
    if(!$r->hasFile('attachment') && !$r->has('attachment'))return [];
    $file=$r->validate(['attachment'=>'required|file|mimes:png,jpg,jpeg|max:1024|dimensions:max_width=4096,max_height=4096'])['attachment'];
    return ['image_type'=>$file->getMimeType(),'attachment'=>base64_encode($file->get())];
 };
 if($action==='tickets'){
    return ['staff'=>$admin?DB::table('users')->where('is_admin',true)->get(['id','name']):[],'rows'=>$scope(DB::table('support_tickets'))->orderByDesc('updated_at')->get()];
 }
 if($action==='new'){
    $d=$r->validate(['subject'=>'required|string|max:120','body'=>'required|string|max:3000']);
    return DB::transaction(function()use($d,$uid,$image){
        $id=DB::table('support_tickets')->insertGetId(['user_id'=>$uid,'subject'=>$d['subject']]);
        DB::table('ticket_posts')->insert(['ticket_id'=>$id,'user_id'=>$uid,'body'=>$d['body']]+$image());
        return ['id'=>$id];
    });
 }
 if(in_array($action,['thread','reply','status','assign','attachment'],true)){
    return DB::transaction(function()use($r,$action,$scope,$admin,$uid,$image){
        $ticket=$scope(DB::table('support_tickets'))->where('id',$r->integer('id'))->lockForUpdate()->first();
        abort_unless($ticket,404);
        if($action==='assign'){
            abort_unless($admin,403);
            $who=$r->validate(['assignee_id'=>'present|nullable|integer'])['assignee_id'];
            abort_if($who!==null&&!DB::table('users')->where('id',$who)->where('is_admin',true)->exists(),422,'Petugas tidak tersedia.');
            DB::table('support_tickets')->where('id',$ticket->id)->update(['assignee_id'=>$who,'updated_at'=>now()]);
            return ['ok'=>true];
        }
        if($action==='attachment'){
            $post=DB::table('ticket_posts')->where('ticket_id',$ticket->id)->whereNotNull('attachment')->find($r->integer('post'));
            abort_unless($post,404);
            return response(base64_decode($post->attachment),200,['Content-Type'=>$post->image_type,
                'Content-Disposition'=>'attachment; filename="ticket-'.$post->id.($post->image_type==='image/png'?'.png':'.jpg').'"',
                'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
        }
        if($action==='thread')return ['rows'=>DB::table('ticket_posts as t')->join('users as u','t.user_id','=','u.id')->where('ticket_id',$ticket->id)->orderBy('t.id')->get(['t.id','t.image_type','t.body','t.created_at','u.name','u.is_admin'])];
        if($action==='status'){
            abort_unless($admin,403);
            $status=$r->validate(['status'=>'required|in:Baru,Diproses,Selesai'])['status'];
        }else{
            abort_if($ticket->status==='Selesai',409,'Tiket telah selesai.');
            $body=$r->validate(['body'=>'required|string|max:3000'])['body'];
            DB::table('ticket_posts')->insert(['ticket_id'=>$ticket->id,'user_id'=>$uid,'body'=>$body]+$image());
            $status=$admin?'Diproses':$ticket->status;
        }
        DB::table('support_tickets')->where('id',$ticket->id)->update(['status'=>$status,'updated_at'=>now()]);
        if($admin)LocalNotices::send($ticket->user_id,(string)Str::uuid(),"Tiket #{$ticket->id} · ".$status.($action==='reply'?' · Balasan baru':''));
        return ['ok'=>true];
    });
 }
 if($action==='notices')return ['rows'=>$scope(DB::table('local_notices'))->orderByDesc('id')->limit(200)->get()];
 if($action==='read')return ['updated'=>DB::table('local_notices')->where('user_id',$uid)->where('id',$r->integer('id'))->update(['read_at'=>now()])];
 if(!$admin){
    abort_unless(BillingMode::simulator() && in_array($action,['my-lab','my-simulate'],true),403);
    $action=substr($action,3);
 }
 if(in_array($action,['gis-directory','subscription-detail'],true)){
    abort_unless($admin,403);
    $result=$action==='gis-directory'
        ? ['rows'=>array_map(fn($row)=>array_diff_key($row,array_flip(['mac','unique_user','unique_ip'])),GisAccount::directory())]
        : GisAccount::subscription($r->integer('id'));
    return response()->json($result)->header('Cache-Control','private, no-store');
 }
 if($action==='gis-account'){
    abort_unless($admin,403);
    return response()->json(GisAccount::detail($r->integer('id')))->header('Cache-Control','private, no-store');
 }
 if($action==='points'){
    $rows=DB::table('gis_points as gp')
        ->leftJoin('subscriptions as s','s.id','=','gp.subscription_id')
        ->leftJoin('users as u','u.id','=','s.user_id')
        ->select('gp.*','u.name as customer_name','s.user_id as customer_id',
            DB::raw("(SELECT CASE WHEN COUNT(*)=1 THEN MIN(d.identity) ELSE NULL END FROM devices d WHERE d.subscription_id=s.id AND d.method='PPPoE') AS pppoe"),
            DB::raw('NULL::text AS billing_status'),DB::raw('NULL::double precision AS optical_rx'),
            DB::raw('NULL::timestamptz AS optical_rx_sampled_at'))
        ->orderBy('gp.id')->get();
        $legacy=[]; $links=SerialLinks::all();
        if(config('billing.legacy_gis') && DB::getSchemaBuilder()->hasTable('gis_legacy_customers')){
            $profiles=GisAccount::profiles();
            $offset=(int)$rows->max('id');
            foreach(DB::table('gis_legacy_customers')->orderBy('legacy_id')->get() as $point){
                $point->id=$offset+$point->legacy_id;
                $point->kind='Pelanggan';
                $point->name='Pelanggan #'.$point->legacy_id;
                if($a=GisAccount::match($point,$profiles)){
                    $point->customer_name=$a['name'] ?: $a['code'];
                    $point->customer_id=$a['code'];
                    $point->pppoe=$a['method']==='pppoe'?$a['username']:null;
                    $point->serial=SerialLinks::gpon($a['serial'],$links);
                }
                if($point->serial)$legacy[]=['id'=>$point->id,'serial'=>$point->serial];
                $point->ont_serial=$point->serial;
                unset($point->serial);
                $rows->push($point);
            }
        }
        $optical = [];
        try {
            if ($rows->isNotEmpty()) {
                $devices = DB::table('gis_points as gp')->join('devices as d', 'd.subscription_id', '=', 'gp.subscription_id')
                    ->where('gp.kind', 'Pelanggan')->whereIn('gp.id', $rows->pluck('id'))->whereNotNull('d.serial')
                    ->get(['gp.id', 'd.serial'])->map(fn ($device) => ['id'=>$device->id,'serial'=>SerialLinks::gpon($device->serial,$links)])->all();
                $devices=array_merge($devices,$legacy);
                if ($devices !== []) {
                    $telemetry = new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
                    $telemetry->exec("SET statement_timeout='3s'");
                    $optical = Telemetry::opticalRx($telemetry, $devices);
                }
            }
        } catch (Throwable) {
            $optical = [];
        }
        foreach ($rows as $row) {
            $sample = $optical[(int) $row->id] ?? null;
            if(isset($row->legacy_id))$row->id=-$row->legacy_id;
            $row->optical_rx = $sample['rx'] ?? null;
            $row->optical_rx_sampled_at = $sample['sampled_at'] ?? null;
        }
    $saved=DB::table('gis_settings')->where('id',1)->first();
    $home=$saved ? ['lat'=>(float)$saved->home_lat,'lng'=>(float)$saved->home_lng,'zoom'=>(int)$saved->home_zoom] : null;
    return ['rows'=>$rows,'services'=>DB::table('subscriptions')->orderBy('location')->get(['id','location']),'home'=>$home];
 }
 if($action==='optics'){
    abort_unless($admin,403);
    $d=$r->validate(['id'=>'required|integer|min:1','local'=>'nullable|numeric|min:0.01|max:99.99',
        'loss'=>'nullable|numeric|min:0|max:60','tx'=>'nullable|numeric|between:-30,30',
        'fiber'=>'nullable|numeric|min:0|max:10','fan'=>'nullable|integer|min:1|max:128',
        'outputs'=>'sometimes|array|max:64','outputs.*'=>'array:port,label,percent,target',
        'outputs.*.port'=>'required|integer|distinct|min:1|max:64','outputs.*.label'=>'nullable|string|max:50',
        'outputs.*.percent'=>'required|numeric|decimal:0,2|gt:0|max:100','outputs.*.target'=>'nullable|integer']);
    return DB::transaction(function()use($d){
        DB::select('SELECT pg_advisory_xact_lock(1296126542)');
        $node=DB::table('gis_points')->find($d['id']);
        abort_unless($node && $node->kind!=='Pelanggan',404);
        if(!empty($d['outputs'])){
            abort_unless($node->kind==='ODP' && !isset($d['local']),422,'Pilih satu mode splitter.');
            $targets=collect($d['outputs'])->pluck('target')->filter(fn($t)=>$t!==null)->map(fn($t)=>(int)$t);
            abort_if($targets->duplicates()->isNotEmpty(),422,'Tujuan output harus unik.');
            $allowed=DB::table('gis_points')->where('parent_id',$node->id)->pluck('id')->push(0);
            if(config('billing.legacy_gis'))$allowed=$allowed->merge(DB::table('gis_legacy_customers')->where('parent_id',$node->id)->pluck('legacy_id')->map(fn($n)=>-$n));
            abort_if($targets->diff($allowed)->isNotEmpty(),422,'Tujuan harus terhubung langsung ke ODP ini.');
            abort_if(abs(array_sum(array_column($d['outputs'],'percent'))-100)>0.001,422,'Total output harus 100%.');
            foreach($d['outputs'] as &$out){
                $out['target']=isset($out['target'])?(int)$out['target']:null;
                $out['port']=(int)$out['port'];
                $out['percent']=(float)$out['percent'];
            }
            unset($out);
        }
        if(isset($d['local'])){
            abort_unless($node->kind==='ODP',422);
            $down=DB::table('gis_points')->where('parent_id',$node->id)->where('kind','ODP')->get();
            abort_if($down->count()>1 || ($down->count() && $down[0]->parent_port!==2),422,'Pilih satu ODP lanjutan di port 2.');
        }
        unset($d['id']);
        DB::table('gis_points')->where('id',$node->id)->update(['optical'=>json_encode($d,JSON_THROW_ON_ERROR)]);
        return ['ok'=>true];
    });
 }
 if($action==='drop'){
    abort_unless($admin && config('billing.legacy_gis'),403);
    $d=$r->validate(['id'=>'required|integer|min:1','bends'=>'present|array|max:300','bends.*'=>'array|size:2',
        'bends.*.0'=>'required|numeric|between:-85,85','bends.*.1'=>'required|numeric|between:-180,180']);
    $point=DB::table('gis_legacy_customers')->where('legacy_id',$d['id'])->first();
    abort_unless($point && $point->parent_id,422);
    $parent=DB::table('gis_points')->find($point->parent_id);
    $seen=[[(float)$point->lat,(float)$point->lng],[(float)$parent->lat,(float)$parent->lng]];
    foreach($d['bends'] as $xy){
        $next=[(float)$xy[0],(float)$xy[1]];
        abort_if(in_array($next,$seen,true),422,'Koordinat jalur berulang.');
        $seen[]=$next;
    }
    DB::table('gis_legacy_customers')->where('legacy_id',$point->legacy_id)->update(['route_json'=>json_encode(array_slice($seen,2))]);
    return ['ok'=>true];
 }
 if($action==='home'){
    abort_unless($admin,403);
    $d=$r->validate([
        'lat'=>'required|numeric|between:-85,85',
        'lng'=>'required|numeric|between:-180,180',
        'zoom'=>'required|integer|between:0,19',
    ]);
    DB::table('gis_settings')->updateOrInsert(['id'=>1],[
        'home_lat'=>(float)$d['lat'],'home_lng'=>(float)$d['lng'],'home_zoom'=>(int)$d['zoom'],
    ]);
    return ['ok'=>true];
 }
 if($action==='point'){
    $d=$r->validate([
        'id'=>'sometimes|nullable|integer|min:1',
        'kind'=>'required|in:OLT,ODC,ODP,Pelanggan','name'=>'required|string|max:100',
        'lat'=>'required|numeric|between:-85,85','lng'=>'required|numeric|between:-180,180',
        'parent_id'=>'nullable|integer|exists:gis_points,id','parent_port'=>'sometimes|nullable|integer|min:1|max:2147483647',
        'capacity'=>'sometimes|nullable|integer|min:0|max:2147483647',
        'splitter_ratio'=>'sometimes|nullable|integer|min:1|max:2147483647',
        'subscription_id'=>'nullable|integer|exists:subscriptions,id',
    ]);
    $bends=$r->validate([
        'bends'=>'nullable|array|max:300','bends.*'=>'array|size:2',
        'bends.*.0'=>'required|numeric|between:-85,85','bends.*.1'=>'required|numeric|between:-180,180',
    ])['bends']??[];
    $id=isset($d['id'])?(int)$d['id']:null;
    unset($d['id']);
    if($d['kind']==='Pelanggan')abort_if(empty($d['subscription_id']),422,'Pilih langganan.');
    else $d['subscription_id']=null;
    if($d['kind']==='OLT'){
        abort_if(($d['parent_port']??null)!==null || $bends!==[],422,'OLT harus menjadi titik akar tanpa port atau jalur masuk.');
        $d['parent_id']=null;
        $d['parent_port']=null;
    }else abort_if(empty($d['parent_id']),422,'Pilih titik asal kabel.');
    $d['route_json']=json_encode(array_values(array_map(fn($point)=>[(float)$point[0],(float)$point[1]],$bends)),JSON_THROW_ON_ERROR);
    try{
        return DB::transaction(function()use($d,$id,$bends){
            DB::select('SELECT pg_advisory_xact_lock(1296126542)');
            $nodes=DB::table('gis_points')->get(['id','kind','parent_id','parent_port','capacity','splitter_ratio','lat','lng','optical'])->keyBy('id');
            $current=$id===null?null:$nodes->get($id);
            abort_unless($id===null || ($current && $current->kind===$d['kind']),404);
            if($current && $current->parent_id && (int)$current->parent_id!==(int)($d['parent_id']??0)){
                $old=json_decode($nodes->get($current->parent_id)->optical??'{}');
                abort_if(collect($old->outputs??[])->contains('target',$id),422,'Lepaskan output splitter lama terlebih dahulu.');
            }
            if($d['kind']!=='OLT'){
                $parent=$nodes->get((int)$d['parent_id']);
                abort_unless($parent,422,'Pilih titik asal kabel.');
                $allowed=match($d['kind']){
                    'ODC'=>['OLT'],
                    'ODP'=>['OLT','ODC','ODP'],
                    'Pelanggan'=>['ODP'],
                };
                abort_unless(in_array($parent->kind,$allowed,true),422,'Jenis titik asal tidak sesuai.');
                $seen=[];
                for($ancestor=$parent;$ancestor!==null;$ancestor=$ancestor->parent_id===null?null:$nodes->get((int)$ancestor->parent_id)){
                    $ancestorId=(int)$ancestor->id;
                    abort_if($id!==null && $ancestorId===$id,422,'Jalur tidak boleh membentuk siklus.');
                    abort_if(isset($seen[$ancestorId]),422,'Graf titik asal sudah membentuk siklus.');
                    $seen[$ancestorId]=true;
                }
                $points=[[(float)$parent->lat,(float)$parent->lng]];
                foreach($bends as $bend){
                    $point=[(float)$bend[0],(float)$bend[1]];
                    abort_if(in_array($point,$points,true),422,'Titik belok harus unik dan berada di antara titik asal dan tujuan.');
                    $points[]=$point;
                }
                $destination=[(float)$d['lat'],(float)$d['lng']];
                abort_if(in_array($destination,$points,true),422,'Titik tujuan tidak boleh mengulang titik asal atau titik belok.');
                $capacityLimit=$parent->capacity===null?null:(int)$parent->capacity;
                $ratioLimit=$parent->splitter_ratio===null?null:(int)$parent->splitter_ratio;
                $existing=$nodes->filter(fn($node)=>(int)($node->parent_id??0)===(int)$parent->id && (int)$node->id!==($id??0));
                $legacyCount=config('billing.legacy_gis') && DB::getSchemaBuilder()->hasTable('gis_legacy_customers') ?
                    DB::table('gis_legacy_customers')->where('parent_id',$parent->id)->count() : 0;
                $used=$existing->count()+1+$legacyCount;
                if(isset(json_decode($parent->optical??'{}')->local) && $d['kind']==='ODP'){
                    abort_unless(($d['parent_port']??null)==2 && !$existing->contains('kind','ODP'),422,'Cascade memakai satu port lanjutan nomor 2.');
                }
                abort_if($capacityLimit!==null && $used>$capacityLimit,422,'Kapasitas titik asal telah penuh.');
                abort_if($ratioLimit!==null && $existing->count()+1>$ratioLimit,422,'Keluaran splitter telah penuh.');
                $portLimit=$capacityLimit===null?$ratioLimit:($ratioLimit===null?$capacityLimit:min($capacityLimit,$ratioLimit));
                if(isset($d['parent_port']) && $d['parent_port']!==null){
                    abort_if($portLimit!==null && (int)$d['parent_port']>$portLimit,422,'Nomor port melebihi kapasitas titik asal.');
                }elseif($current && (int)($current->parent_id??0)===(int)$parent->id){
                    $d['parent_port']=$current->parent_port;
                }else{
                    $d['parent_port']=null;
                }
            }
            if($id!==null){
                $children=$nodes->filter(fn($node)=>(int)($node->parent_id??0)===$id);
                $capacity=array_key_exists('capacity',$d)?$d['capacity']:$current->capacity;
                $ratio=array_key_exists('splitter_ratio',$d)?$d['splitter_ratio']:$current->splitter_ratio;
                $capacityLimit=$capacity===null?null:(int)$capacity;
                $ratioLimit=$ratio===null?null:(int)$ratio;
                $used=$children->count();
                if(config('billing.legacy_gis') && DB::getSchemaBuilder()->hasTable('gis_legacy_customers')){
                    $used+=DB::table('gis_legacy_customers')->where('parent_id',$id)->count();
                }
                $highestPort=$children->max(fn($node)=>$node->parent_port===null?0:(int)$node->parent_port)??0;
                abort_if($capacityLimit!==null && ($used>$capacityLimit || $highestPort>$capacityLimit),422,'Kapasitas tidak boleh lebih kecil dari port atau anak yang sudah terpasang.');
                abort_if($ratioLimit!==null && ($children->count()>$ratioLimit || $highestPort>$ratioLimit),422,'Rasio splitter tidak boleh lebih kecil dari output yang sudah terpasang.');
            }
            if($id!==null){
                abort_unless(DB::table('gis_points')->where('id',$id)->update($d),404);
                return ['ok'=>true];
            }
            return ['id'=>DB::table('gis_points')->insertGetId($d)];
        });
    }catch(\Illuminate\Database\UniqueConstraintViolationException){abort(409,'Nama, port, atau langganan sudah dipakai.');}
 } abort_unless(BillingMode::simulator(),404);
 if($action==='remind')return ['count'=>LocalNotices::reminders()];
 if($action==='lab')return ['rows'=>DB::table('subscriptions as s')->joinSub(QaCycle::quotes(),'quote','quote.id','=','s.id')->leftJoin('qa_scenarios as q','s.id','=','q.subscription_id')->when(!$admin,fn($query)=>$query->where('s.user_id',$uid))->orderBy('s.id')->get(['s.id','s.location','s.plan','quote.price','quote.invoice_id','quote.due_date','q.dns','q.blocked','q.payment','q.reference','q.amount','q.clock_date','q.next_due','q.dns21','q.dns23','q.down21','q.down23','q.scheduled'])];
 abort_unless($action==='simulate',404);
 return DB::transaction(function()use($r,$uid,$admin){
    $s=DB::table('subscriptions')->where('id',$r->integer('id'))->lockForUpdate()->first();
    abort_unless($s && ($admin || $s->user_id===$uid),404);
    $q=DB::table('qa_scenarios')->where('subscription_id',$s->id);
    $old=$q->first();
    $op=$r->validate(['op'=>'required|in:toggle21,toggle23,dns,liveclock,day1,day2,block,restore,checkout,PAID,FAILED,EXPIRED,reset'])['op'];
    abort_unless($admin || in_array($op,['dns','checkout'],true),403);
    if($op==='reset')return ['count'=>$q->delete()];
    if(in_array($op,['toggle21','toggle23'],true)){
        $key='down'.substr($op,-2);
        $values=[$key=>!($old->$key??false)];
    }
    elseif($op==='dns')$values=$r->validate(['dns'=>['required','string',\Illuminate\Validation\Rule::in(SmartDns::PROFILES)]]);
    elseif(in_array($op,['liveclock','day1','day2'],true)){
        abort_unless($s->due_date,422,'Atur jatuh tempo dahulu.');
        $due=\Carbon\CarbonImmutable::parse(QaCycle::quotes()->where('sub.id',$s->id)->first()->due_date,'Asia/Jakarta');
        $today=$op==='liveclock'?\Carbon\CarbonImmutable::today('Asia/Jakarta'):$due->addDays($op==='day1'?1:2);
        $values=['scheduled'=>true,'clock_date'=>$op==='liveclock'?null:$today->toDateString(),'blocked'=>$old?->payment!=='PAID' && $today->gte($due->addDays(2))];
    }
    elseif(in_array($op,['block','restore']))$values=['scheduled'=>false,'blocked'=>$op==='block'];
    elseif($op==='checkout'){
        abort_if($old?->payment==='PAID',409,'Reset simulasi untuk mengulang.');
        abort_if($old?->payment==='PENDING',409,'Transaksi masih menunggu.');
        $quote=QaCycle::quotes()->where('sub.id',$s->id)->first();
        abort_if(!$quote->invoice_id && $s->billing_mode==='postpaid',409,'Belum ada tagihan pascabayar.');
        abort_if(!$admin && $quote->price<=0,422);
        $amount=$quote->price>0?(int)$quote->price:$r->validate(['test_amount'=>'required|integer|min:1|max:999999999999'])['test_amount'];
        $values=['payment'=>'PENDING','dispatch_at'=>now()->addSeconds(6),'reference'=>(string)Str::uuid(),'amount'=>$amount];
    }else{
        abort_unless($old && $old->reference && $old->reference===$r->input('reference') && $r->integer('amount')===$old->amount,409,'Referensi atau nominal berbeda.');
        if($old->payment===$op)return ['ok'=>true];
        abort_unless($old->payment==='PENDING',409,'Transaksi sudah selesai.');
        $values=['payment'=>$op,'dispatch_at'=>null];
        if($op==='PAID')$values+=\App\QaCycle::renew($s,$old);
    }
    DB::table('qa_scenarios')->updateOrInsert(['subscription_id'=>$s->id],$values+['updated_at'=>now()]);
    return ['ok'=>true];
 });
}
}
