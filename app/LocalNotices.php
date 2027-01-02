<?php
namespace App;
use Illuminate\Support\Facades\DB;

final class LocalNotices {
 public static function reminders():int {
 return DB::affectingStatement("INSERT INTO local_notices(user_id,event_key,channel,body)
 SELECT i.user_id,'invoice:'||i.id||':'||r.day,r.channel,
 r.label||' · '||i.location||' · Rp'||i.amount||' · jatuh tempo '||i.due_date
 FROM invoices i LEFT JOIN manual_payments p ON p.invoice_id=i.id
 CROSS JOIN (VALUES(-7,'Email','Tagihan H−7'),(-3,'WhatsApp','Pengingat H−3'),(2,'WhatsApp','Tagihan lewat jatuh tempo H+2')) r(day,channel,label)
 WHERE p.invoice_id IS NULL AND i.due_date+r.day=(now() AT TIME ZONE 'Asia/Jakarta')::date
 ON CONFLICT(event_key) DO NOTHING");
 }
 public static function send(int $user,string $key,string $body):void {
 DB::table('local_notices')->insertOrIgnore(['user_id'=>$user,'event_key'=>$key,'channel'=>'Portal','body'=>$body]);
 }
}
