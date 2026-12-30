<?php
use App\Invoices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Route};

Route::post('/billing/{action}',function(Request $r,string $action){
    $user=$r->user();
    abort_unless($user->is_admin || $action==='list',403);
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
        ->paginate(50,['i.id','i.plan','i.location','i.amount','i.due_date','u.name','p.paid_at','p.next_due']);
    return response()->json($bills)->header('Cache-Control','no-store');
})->whereIn('action',['list','issue','pay'])->middleware(['auth','throttle:60,1']);
