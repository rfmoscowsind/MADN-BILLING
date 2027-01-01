<?php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Route};
use App\Invoices;

Route::middleware(['auth','throttle:40,1'])->group(function(){
 Route::get('/billing/proof/{id}',function(Request $r,int $id){
    $p=DB::table('transfer_proofs as t')->join('invoices as i','t.invoice_id','=','i.id')
      ->where('t.id',$id)->when(!$r->user()->is_admin,fn($q)=>$q->where('i.user_id',$r->user()->id))->first(['image','mime']);
    abort_unless($p,404);
    return response(base64_decode($p->image),200,['Content-Type'=>$p->mime,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff','Content-Security-Policy'=>"default-src 'none'; sandbox"]);
 })->whereNumber('id');

 Route::post('/billing/proof',function(Request $r){
    $r->validate(['id'=>'required|integer','proof'=>'required|file|max:1536|mimetypes:image/jpeg,image/png|dimensions:max_width=4096,max_height=4096']);
    return DB::transaction(function()use($r){
        $i=DB::table('invoices')->where('id',$r->integer('id'))->where('user_id',$r->user()->id)->lockForUpdate()->first();
        abort_unless($i,404);
        abort_if(DB::table('manual_payments')->where('invoice_id',$i->id)->exists()||DB::table('transfer_proofs')->where('invoice_id',$i->id)->whereNull('reviewed_at')->exists(),409,'Sudah dibayar atau sedang diperiksa.');
        $file=$r->file('proof');
        return ['id'=>DB::table('transfer_proofs')->insertGetId(['invoice_id'=>$i->id,'image'=>base64_encode($file->get()),'mime'=>$file->getMimeType()])];
    });
 });
 Route::post('/billing/reject',function(Request $r){
    abort_unless($r->user()->is_admin,403);
    $r->validate(['proof'=>'required|integer']);
    abort_unless(DB::table('transfer_proofs')->where('id',$r->integer('proof'))->whereNull('reviewed_at')
      ->update(['reviewed_at'=>now(),'reviewed_by'=>$r->user()->id,'rejected'=>true]),409);
    return ['ok'=>true];
 });
 Route::post('/billing/settle',function(Request $r){
    abort_unless($r->user()->is_admin,403);
    $d=$r->validate(['ids'=>'required|array|min:1|max:50','ids.*'=>'required|integer|min:1|distinct',
     'amount'=>'required|integer|min:0|max:99999999999','credit'=>'required|integer|min:0|max:99999999999',
     'method'=>'required|in:transfer,cash','reference'=>'required|string|max:80','proof'=>'nullable|integer|min:1']);
    $ids=array_values(array_map('intval',$d['ids']));sort($ids);
    $ref=strtoupper(trim($d['reference']));
    $cash=(int)$d['amount'];$credit=(int)$d['credit'];$proof=$d['proof']??null;
    try{return DB::transaction(function()use($ids,$ref,$cash,$credit,$proof,$d,$r){
        $owner=DB::table('invoices')->where('id',$ids[0])->value('user_id');
        abort_unless($owner,404);
        DB::table('users')->where('id',$owner)->lockForUpdate()->first();
        $rows=DB::table('invoices')->whereIn('id',$ids)->where('user_id',$owner)->orderBy('id')->lockForUpdate()->get();
        abort_unless(count($ids)===$rows->count(),422,'Pilih tagihan satu pelanggan.');
        $delta=$cash-$rows->sum('amount');
        abort_unless(max(0,-$delta)===$credit,422,'Periksa nominal dan pemakaian deposit.');
        $old=DB::table('settlements')->where('reference',$ref)->first();
        if($old){
          abort_unless(json_decode($old->invoice_ids,true)===$ids && $old->incoming==$cash && $old->method===$d['method'] && $old->proof_id==$proof,409,'Referensi berbeda transaksi.');
          return ['id'=>$old->id];
        }
        abort_if(DB::table('manual_payments')->whereIn('invoice_id',$ids)->orWhere('reference',$ref)->exists(),409,'Tagihan atau referensi sudah dibayar.');
        abort_if(DB::table('settlements')->where('user_id',$owner)->sum('delta')<$credit,422,'Saldo deposit kurang.');
        $pending=DB::table('transfer_proofs')->whereIn('invoice_id',$ids)->whereNull('reviewed_at')->lockForUpdate()->pluck('id')->all();
        abort_unless($pending===($proof?[(int)$proof]:[])&&(!$proof||($cash>0&&$d['method']==='transfer')),409,'Periksa bukti transfer terbaru. Proses satu bukti per transaksi.');
        $actor=$r->user()->id;
        $id=DB::table('settlements')->insertGetId(['user_id'=>$owner,'actor'=>$actor,'reference'=>$ref,'method'=>$d['method'],'incoming'=>$cash,'delta'=>$delta,'invoice_ids'=>json_encode($ids),'proof_id'=>$proof]);
        if($proof) DB::table('transfer_proofs')->where('id',$proof)->update(['reviewed_at'=>now(),'reviewed_by'=>$actor]);
        foreach($rows as $n=>$i){
           Invoices::pay($i->id,$i->amount,$n?"BATCH-$id-$i->id":$ref,$actor,$d['method']);
           DB::table('manual_payments')->where('invoice_id',$i->id)->update(['settlement_id'=>$id]);
        }
        return ['id'=>$id];
    },3);}catch(Illuminate\Database\UniqueConstraintViolationException){abort(409,'Referensi sudah dipakai.');}
 });
});
