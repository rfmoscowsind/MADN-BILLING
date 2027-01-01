<?php
use App\Invoices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Route};

require __DIR__.'/settlements.php';

Route::post('/billing/{action}',function(Request $r,string $action){
    $user=$r->user();
    abort_unless($user->is_admin || $action==='list',403);
    if($action==='extras'){
        $d=$r->validate(['id'=>'required|integer','items'=>'present|array|max:30','items.*'=>'array:name,amount',
            'items.*.name'=>'required|string|max:80|distinct:ignore_case','items.*.amount'=>'required|integer|min:1|max:999999999']);
        abort_unless(DB::table('subscriptions')->where('id',$d['id'])->update(['extras'=>json_encode(array_values($d['items']))]),404);
        return ['ok'=>true];
    }
    if($action==='expense'){
        $data=$r->validate(['spent_on'=>'required|date_format:Y-m-d','category'=>'required|string|max:60',
            'description'=>'required|string|max:200','amount'=>'required|integer|min:1|max:999999999999',
            'reference'=>'required|string|max:100']);
        $data['reference']=strtoupper(trim($data['reference']));
        try{DB::table('expenses')->insert($data+['actor'=>$user->id]);}
        catch(Illuminate\Database\UniqueConstraintViolationException){abort(409,'Referensi pengeluaran sudah dipakai.');}
        return ['ok'=>true];
    }
    if(in_array($action,['report','export'],true)){
        $month=$r->validate(['month'=>'required|date_format:Y-m'])['month'];
        $start=\Carbon\CarbonImmutable::parse($month.'-01','Asia/Jakarta');
        $end=$start->addMonth();
        $summary=DB::table('invoices as i')->leftJoin('manual_payments as p','i.id','=','p.invoice_id')
            ->where('i.due_date','>=',$start->toDateString())->where('i.due_date','<',$end->toDateString())
            ->selectRaw('count(*) as total, coalesce(sum(i.amount),0) as issued, coalesce(sum(i.amount) filter(where p.invoice_id is null),0) as outstanding')->first();
        $summary->received=DB::table('cash_lines')->where('paid_at','>=',$start->utc())->where('paid_at','<',$end->utc())->sum('amount');
        $costs=DB::table('expenses')->where('spent_on','>=',$start->toDateString())->where('spent_on','<',$end->toDateString());
        $summary->spent=(clone $costs)->sum('amount');
        $summary->net=$summary->received-$summary->spent;
        if($action==='export'){
            return response()->streamDownload(function()use($costs,$summary,$start,$end){
                $out=fopen('php://output','w');
                $line=static function(array $row)use($out){
                    foreach($row as &$v)if(is_string($v)&&preg_match('/^[\\s\\x00-\\x20]*[=+@-]/u',$v))$v="'".$v;
                    fputcsv($out,$row,',','"','');
                };
                $line(['Jenis','Tanggal WIB','Referensi','Keterangan','Rp']);
                foreach(DB::table('invoices')->where('due_date','>=',$start->toDateString())->where('due_date','<',$end->toDateString())->orderBy('id')->cursor() as $i)
                    $line(['Jatuh tempo',$i->due_date,$i->id,$i->plan,$i->amount]);
                foreach(DB::table('cash_lines')->where('paid_at','>=',$start->utc())->where('paid_at','<',$end->utc())->orderBy('paid_at')->cursor() as $p)
                    $line(['Penerimaan',\Carbon\CarbonImmutable::parse($p->paid_at)->setTimezone('Asia/Jakarta')->toDateString(),$p->reference,($p->invoice_id?'Invoice #'.$p->invoice_id:'Deposit').' · '.match($p->method){'cash'=>'Tunai','transfer'=>'Transfer',default=>'Belum tercatat'},$p->amount]);
                foreach($costs->orderBy('spent_on')->cursor() as $e)$line(['Pengeluaran',$e->spent_on,$e->reference,$e->category.' · '.$e->description,$e->amount]);
                $line(['Arus kas bersih','','','',$summary->net]);
                fclose($out);
            },'laporan-'.$month.'.csv',['Content-Type'=>'text/csv; charset=UTF-8']);
        }
        $daily=DB::select("WITH totals AS (
            SELECT due_date AS day,amount AS billed,0 AS paid,0 AS spent FROM invoices WHERE due_date>=? AND due_date<?
            UNION ALL SELECT (paid_at AT TIME ZONE 'Asia/Jakarta')::date,0,amount,0 FROM cash_lines WHERE paid_at>=? AND paid_at<?
            UNION ALL SELECT spent_on,0,0,amount FROM expenses WHERE spent_on>=? AND spent_on<?)
            SELECT day,sum(billed) billed,sum(paid) paid,sum(spent) spent FROM totals GROUP BY day ORDER BY day",
            [$start->toDateString(),$end->toDateString(),$start->utc(),$end->utc(),$start->toDateString(),$end->toDateString()]);
        $receipts=DB::table('cash_lines as p')
            ->where('p.paid_at','>=',$start->utc())->where('p.paid_at','<',$end->utc())
            ->selectRaw("(p.paid_at AT TIME ZONE 'Asia/Jakarta')::date as day, p.plan, p.method, count(p.invoice_id) as bills, sum(p.amount) as amount")
            ->groupBy('day','p.plan','p.method')->orderBy('day')->orderBy('p.plan')->get();
        return ['receipts'=>$receipts,'daily'=>$daily,'expenses'=>$costs->orderByDesc('spent_on')->orderByDesc('id')->limit(50)->get(),'summary'=>$summary,'services'=>DB::table('subscriptions as s')->join('users as u','u.id','=','s.user_id')
            ->orderBy('u.name')->get(['s.id','u.name','s.location','s.extras'])];
    }
    if($action==='issue') return ['issued'=>Invoices::issue()];
    if($action==='pay'){
        $data=$r->validate(['id'=>'required|integer|min:1','amount'=>'required|integer|min:1','method'=>'sometimes|in:cash,transfer','reference'=>'required|string|max:100']);
        try {
            Invoices::pay($data['id'],$data['amount'],strtoupper(trim($data['reference'])),$user->id,$data['method']??'transfer');
        } catch(Illuminate\Database\UniqueConstraintViolationException){
            abort(409,'Referensi pembayaran sudah dipakai.');
        }
        return ['ok'=>true];
    }
    $params=$r->validate(['q'=>'nullable|string|max:100','status'=>'nullable|in:paid,open,late','page'=>'nullable|integer|min:1']);
    $term=trim($params['q']??'');
    $status=$params['status']??'';
    $bills=DB::table('invoices as i')->join('users as u','i.user_id','=','u.id')
        ->leftJoin('manual_payments as p','p.invoice_id','=','i.id')
        ->leftJoin('settlements as st','st.id','=','p.settlement_id')
        ->when(!$user->is_admin,fn($q)=>$q->where('i.user_id',$user->id))
        ->when($term!=='',fn($q)=>$q->where(function($sub)use($term){
            foreach(['u.name','i.location','i.plan'] as $field)$sub->orWhere($field,'ilike','%'.$term.'%');
            if(ctype_digit(ltrim($term,'#')))$sub->orWhere('i.id',(int)ltrim($term,'#'));
        }))
        ->when($status==='paid',fn($q)=>$q->whereNotNull('p.paid_at'))
        ->when(in_array($status,['open','late'],true),fn($q)=>$q->whereNull('p.paid_at'))
        ->when($status==='late',fn($q)=>$q->where('i.due_date','<',now('Asia/Jakarta')->toDateString()))
        ->orderByRaw('p.paid_at IS NOT NULL, i.due_date DESC, i.id DESC')
        ->paginate(50,[DB::raw('(SELECT coalesce(sum(delta),0) FROM settlements WHERE user_id=i.user_id) balance'),
            DB::raw('(SELECT id FROM transfer_proofs WHERE invoice_id=i.id AND NOT rejected ORDER BY id DESC LIMIT 1) proof'),
            DB::raw('(SELECT rejected FROM transfer_proofs WHERE invoice_id=i.id ORDER BY id DESC LIMIT 1) rejected'),
            'i.user_id','i.id','i.plan','i.location','i.amount','i.extras','i.billing_mode','i.period_start','i.period_end','i.due_date','u.name','p.paid_at','p.next_due','p.method','st.id as receipt','st.delta','st.incoming']);
    return response()->json($bills)->header('Cache-Control','no-store');
})->whereIn('action',['list','issue','pay','report','extras','expense','export'])->middleware(['auth','throttle:60,1']);
