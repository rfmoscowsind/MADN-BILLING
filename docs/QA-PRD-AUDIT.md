# Audit QA MADN Network · 1 Januari 2027

Acuan [MADN-BILLING-SPEC](https://github.com/rfmoscowsind/MADN-BILLING-SPEC/tree/main/docs) PRD dan Step 00–10, baseline 5728ab7. Pemeriksaan berbasis kode, skema dan uji terpilih. Bukti lama perlu diuji ulang untuk penerimaan. Semua tahap masih parsial atau tertahan. Keputusan rilis **tahan produksi**.

|Tahap|Bukti atau implementasi|Kekurangan atau uji yang belum terbukti|
|---|---|---|
|00 Infrastruktur|Aplikasi QA terpisah, dump PostgreSQL dapat didaftar, arsip kode dan manifest|Uji restore terisolasi, kesesuaian host tujuan dan kapasitas|
|01 Fondasi|Laravel, Vue, PostgreSQL, login dan pembatasan laporan admin, API v1|Peran teknisi terpisah, audit menyeluruh, pengaturan identitas, rekening, nomor invoice, kebijakan dan gateway. Uji migrasi kosong dan pencabutan akses|
|02 Integrasi|Pengaturan ACS/router, inventaris dan pembacaan ONU|Uji koneksi dan status sukses per driver, pengaturan OLT dan DNS, TLS, lock, backoff dan timeout parsial|
|03 Data layanan|Paket, media, beberapa lokasi per akun, add-on berulang|Kolom status siklus layanan dan koordinat tidak terlihat pada subscriptions. Lengkapi suspend, arsip, reaktivasi, pengembalian perangkat, add-on sekali, perubahan paket per lokasi dan rollback binding|
|04 Kolektor|Trafik, WAN, event OLT, detail ONU dari gangguan|Belum ada bukti lengkap retensi enam bulan, deduplikasi alarm, reset counter, ONU hilang dan waktu reconnect per putus|
|05 Pembayaran|Prabayar, pascabayar, tunai dan transfer, snapshot, CSV, uji callback lokal|Bukti transfer, alokasi satu pembayaran ke beberapa invoice, deposit, rekonsiliasi gateway, outbox dan retry. QA menguji H+2. Contoh PRD tanggal 10 ke 13 berarti H+3. Tetapkan sebelum aktivasi. Jangan aktifkan redirect, notifikasi atau gateway eksternal|
|06 DNS|Uji lokal dua resolver|Verifikasi IP unik, revisi terbaru, pergantian IP, kegagalan parsial, resync dan domain kontrol di lab|
|07 Dashboard|Ringkasan, NOC, Billing, hari dan bulan WIB, rekap paket dan metode, biaya, ekspor|Akun billing, arsip GIS dan sesi jaringan berbeda. Rekonsiliasi pelanggan aktif per layanan, gateway, rentang tanggal lintas bulan, kesehatan DNS dan router, detail akun dari ONU|
|08 GIS|Peta, jalur, detail dan splitter multi-output|Uji port eksklusif, dampak downstream, perubahan core, versi dan pemulihan jalur|
|09 Portal|Menu pelanggan, notifikasi lokal, tiket dan pembatasan lampiran|Verifikasi registrasi ditunda sampai inti stabil. Uji perangkat Android fisik, lintas akun, Wi-Fi bersyarat, grafik per lokasi dan DNS parsial|
|10 Migrasi|Belum cutover|Impor idempoten seluruh entitas, rekonsiliasi saldo dan jurnal, latihan pemulihan satu penulis, izin eksplisit|

## Verifikasi dan pemulihan

Jalankan typecheck, build di LXC, migrasi payment_method saja, kemudian skrip QA transaksional pada database QA. Pertahankan nilai NULL untuk pembayaran historis tanpa metode. Grafik memakai paid_at WIB dan nama paket pada invoice. Piutang memakai jatuh tempo. Tidak menghitung callback simulasi sebagai kas.

Rollback dengan mengembalikan kode dan manifest sebelumnya, pertahankan aset lama dan kolom method nullable untuk menjaga bukti pembayaran. Jangan memulihkan dump di atas transaksi baru. Rekonsiliasi dahulu di salinan terpisah.

Hasil sesi ini: lint PHP, typecheck dan build lulus. Skrip qa-postpaid, qa-extras, qa-workspace, qa-mobile-ticket dan qa-check-cycle melaporkan PASS, termasuk retry tunai dan jumlah rekap. qa-catalog menolak database ini sesuai guard. Chromium HTTPS membuka 16 menu admin dan 5 pelanggan pada 1440 dan 360 px tanpa overflow dokumen. Pencarian menu, pilihan tunai, detail ONU HTTP 200 dan penolakan laporan pelanggan HTTP 403 diperiksa. Akun browser sementara tanpa langganan. Belum ada uji visual setiap dialog, grafik berisi transaksi di browser atau E2E penuh.
