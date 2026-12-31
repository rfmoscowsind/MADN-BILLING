package id.madn.portal.qa;
import android.app.Activity;
import android.os.Bundle;
import android.widget.*;
import java.io.*;
import java.net.*;
import java.util.concurrent.*;
import org.json.*;

public class Portal extends Activity {
 final ExecutorService worker=Executors.newSingleThreadExecutor();
 String token="",tab="Langganan";
 LinearLayout box;
 TextView notice;
 boolean busy;
 int dp(int n){return Math.round(n*getResources().getDisplayMetrics().density);}
 public void onCreate(Bundle state){super.onCreate(state);login();}
 protected void onDestroy(){worker.shutdownNow();super.onDestroy();}
 void screen(){
 ScrollView scroll=new ScrollView(this);
 scroll.setBackgroundColor(0xfff2f5f7);
 box=new LinearLayout(this);box.setOrientation(1);box.setPadding(dp(20),dp(50),dp(20),dp(42));
 scroll.addView(box);setContentView(scroll);
 label("MADN Network",25);notice=label("Portal pelanggan · QA",14);
 }
 TextView label(String s,int size){
 TextView t=new TextView(this);t.setText(s);t.setTextSize(size);t.setTextColor(0xff063944);t.setPadding(0,dp(8),0,dp(8));box.addView(t);return t;
 }
 EditText field(String hint){EditText e=new EditText(this);e.setHint(hint);box.addView(e);return e;}
 void button(LinearLayout row,String title,Runnable action){
 Button b=new Button(this);b.setAllCaps(false);b.setText(title);b.setTextColor(0xffffffff);b.setBackgroundTintList(android.content.res.ColorStateList.valueOf(0xff007867));b.setOnClickListener(v->{if(!busy)action.run();});row.addView(b);
 }
 void login(){
 refreshId++;token="";screen();EditText phone=field("Nomor HP"),pass=field("Kata sandi");phone.setInputType(3);pass.setInputType(129);
 button(box,"Masuk",()->request("login","phone",phone.getText().toString(),"password",pass.getText().toString()));
 }
 String rupiah(long n){return "Rp"+java.text.NumberFormat.getIntegerInstance(new java.util.Locale("id","ID")).format(n);}
 void service(JSONObject o){
  JSONObject sim=o.optJSONObject("simulation");
  if(sim==null)return;
  String id=o.optString("id"),status=sim.isNull("payment")?"Belum dibuat":sim.optString("payment");
  label("Simulasi · "+status+(sim.optBoolean("blocked")?" · Terisolir":""),14);
  if(!sim.isNull("next_due"))label("Jatuh tempo simulasi "+sim.optString("next_due"),14);
  long due=o.optLong("checkout_amount");
  if(due>0&&!status.equals("PAID")&&!status.equals("PENDING")){
   button(box,"Simulasi TriPay · "+rupiah(due),()->request("checkout","subscription_id",id));
  }
  if(status.equals("PENDING"))label("Menunggu pembayaran otomatis",14);
  label("DNS 21 · "+(sim.isNull("dns21")?"Resolve only":sim.optString("dns21"))+"   DNS 23 · "+(sim.isNull("dns23")?"Resolve only":sim.optString("dns23")),14);
  button(box,"Pilih Smart DNS · QA",()->{
   String[] profiles={"Resolve only","Adblock","Family"};
   new android.app.AlertDialog.Builder(this).setTitle("Profil DNS simulasi").setItems(profiles,(dialog,index)->request("dns","subscription_id",id,"dns",profiles[index])).show();
  });
 }
 int refreshId;
 void home(JSONObject data){
 int current=++refreshId;
 boolean pending=false;
 screen();HorizontalScrollView nav=new HorizontalScrollView(this);LinearLayout row=new LinearLayout(this);nav.addView(row);box.addView(nav);
 for(String name:new String[]{"Langganan","Tagihan","Tiket","Notifikasi"})button(row,name,()->{tab=name;home(data);});
 label(tab,21);JSONArray items=data.optJSONArray(tab);
 if(items==null||items.length()==0)label("Belum ada data.",15);
 else for(int i=0;i<items.length();i++){
 JSONObject o=items.optJSONObject(i);StringBuilder text=new StringBuilder();
 for(String k:new String[]{"location","plan","amount","due_date","subject","status","message","body","created_at"})
 if(!o.isNull(k))text.append(k.equals("amount")?"Rp ":k.equals("due_date")?"Jatuh tempo ":"").append(o.optString(k)).append("\n");
 if(!o.isNull("billing_mode"))text.append("postpaid".equals(o.optString("billing_mode"))?"Pascabayar\n":"Prabayar\n");
 JSONArray addons=o.optJSONArray("addons");
 if(addons!=null)for(int j=0;j<addons.length();j++){
  JSONObject addon=addons.optJSONObject(j);
  if(addon!=null)text.append("+ ").append(addon.optString("name")).append(" · ").append(rupiah(addon.optLong("amount"))).append("\n");
 }
 TextView t=label(text.toString().trim(),16);t.setBackgroundColor(0xffffffff);t.setPadding(dp(12),dp(12),dp(12),dp(12));label("",1);
 if(tab.equals("Langganan")){service(o);JSONObject s=o.optJSONObject("simulation");pending|=s!=null&&"PENDING".equals(s.optString("payment"));}
 }
 if(tab.equals("Tiket")){EditText subject=field("Judul"),body=field("Pesan");button(box,"Buat tiket",()->request("ticket","subject",subject.getText().toString(),"body",body.getText().toString()));}
 if(pending)box.postDelayed(()->{if(!isDestroyed()&&current==refreshId&&!busy&&!token.isEmpty())request("home");},5000);
 button(box,"Perbarui",()->request("home"));button(box,"Keluar",()->request("logout"));
 }
 void request(String action,String... args){
 busy=true;notice.setText("Memuat…");String auth=token;
 worker.execute(()->{
 try{
 JSONObject payload=new JSONObject();for(int i=0;i<args.length;i+=2)payload.put(args[i],args[i+1]);
 HttpURLConnection c=(HttpURLConnection)new URL(Endpoint.BASE+action).openConnection();
 c.setInstanceFollowRedirects(false);c.setConnectTimeout(8000);c.setReadTimeout(12000);c.setDoOutput(true);c.setRequestMethod("POST");
 c.setRequestProperty("Content-Type","application/json");c.setRequestProperty("Accept","application/json");
 if(!auth.isEmpty())c.setRequestProperty("Authorization","Bearer "+auth);
 try(OutputStream out=c.getOutputStream()){out.write(payload.toString().getBytes("UTF-8"));}
 int status=c.getResponseCode();
 if(status!=200){c.disconnect();runOnUiThread(()->{busy=false;if(status==401||action.equals("logout"))login();notice.setText(status==401?"Periksa akun atau masuk kembali.":"Permintaan ditolak · "+status);});return;}
 StringBuilder raw=new StringBuilder();
 try(BufferedReader reader=new BufferedReader(new InputStreamReader(c.getInputStream(),"UTF-8"))){String line;while((line=reader.readLine())!=null)raw.append(line);}finally{c.disconnect();}
 JSONObject data=new JSONObject(raw.toString());
 runOnUiThread(()->{busy=false;if(action.equals("logout"))login();else if(action.equals("home"))home(data);else{if(action.equals("login"))token=data.optString("token");request("home");}});
 }catch(Exception e){runOnUiThread(()->{busy=false;if(action.equals("logout"))login();notice.setText("Koneksi gagal. Periksa jaringan QA.");});}
 });
 }
}
