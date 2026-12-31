<?php
use App\Invoices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Route};

Route::post('/billing/{action}',function(Request $r,string $action){
    $user=$r->user();
    abort_unless($user->is_admin || $action==='list',403);
    if($action==='extras'){
        $d=$r->validate(['id'=>'required|integer','items'=>'present|array|max:30','items.*'=>'array:name,amount',
            'items.*.name'=>'required|string|max:80|distinct:ignore_case','items.*.amount'=>'required|integer|min:1|max:999999999']);
        abort_unless(DB::table('subscriptions')->where('id',$d['id'])->update(['extras'=>json_encode(array_values($d['items']))]),404);
        return ['ok'=>true];
    }
    if($action==='report'){
        $month=$r->validate(['month'=>'required|date_format:Y-m'])['month'];
        $start=\Carbon\CarbonImmutable::parse($month.'-01','Asia/Jakarta');
        $end=$start->addMonth();
        $summary=DB::table('invoices as i')->leftJoin('manual_payments as p','i.id','=','p.invoice_id')
            ->where('i.due_date','>=',$start->toDateString())->where('i.due_date','<',$end->toDateString())
            ->selectRaw('count(*) as total, coalesce(sum(i.amount),0) as issued, coalesce(sum(i.amount) filter(where p.invoice_id is null),0) as outstanding')->first();
        $summary->received=DB::table('manual_payments')->where('paid_at','>=',$start->utc())->where('paid_at','<',$end->utc())->sum('amount');
        return ['summary'=>$summary,'services'=>DB::table('subscriptions as s')->join('users as u','u.id','=','s.user_id')
            ->orderBy('u.name')->get(['s.id','u.name','s.location','s.extras'])];
    }
    if($action==='issue') return ['issued'=>Invoices::issue()];
    if($action==='pay'){
        $data=$r->validate(['id'=>'required|integer|min:1','amount'=>'required|integer|min:1','reference'=>'required|string|max:100']);
        try {
            Invoices::pay($data['id'],$data['amount'],strtoupper(trim($data['reference'])),$user->id);
        } catch(Illuminate\Database\UniqueConstraintViolationException){
            abort(409,'Referensi pembayaran sudah dipakai.');
        }
        return ['ok'=>true];
    }
    $bills=DB::table('invoices as i')->join('users as u','i.user_id','=','u.id')
        ->leftJoin('manual_payments as p','p.invoice_id','=','i.id')
        ->when(!$user->is_admin,fn($q)=>$q->where('i.user_id',$user->id))
        ->orderByRaw('p.paid_at IS NOT NULL, i.due_date DESC, i.id DESC')
        ->paginate(50,['i.id','i.plan','i.location','i.amount','i.extras','i.due_date','u.name','p.paid_at','p.next_due']);
    return response()->json($bills)->header('Cache-Control','no-store');
})->whereIn('action',['list','issue','pay','report','extras'])->middleware(['auth','throttle:60,1']);
