# Mock halaman isolir MikroTik

Pratinjau QA tersedia di /mikrotik/isolation/login.html. File mandiri, CSS inline, tanpa font, gambar atau skrip eksternal. Variabel HotSpot RouterOS yang dipakai adalah $(username).

File ini adalah mock tampilan. Rincian tagihan, status pembayaran dan tautan billing belum terhubung.

## Catatan pemasangan

RouterOS menyajikan halaman HotSpot dari direktori yang dipilih pada profil HotSpot. Simpan salinan penuh direktori HotSpot yang sudah ada sebelum mengganti halaman.

Jaringan pelanggan saat ini menggunakan PPPoE. File HotSpot ini tidak otomatis muncul untuk sesi PPPoE yang sudah tersambung. Isolir PPPoE masih membutuhkan aturan firewall yang hanya mengenai IP pelanggan uji, akses ke DNS dan portal billing, serta jalur redirect yang diuji. Jangan memasang profil HotSpot atau redirect global untuk mengaktifkan mock.

Jangan gunakan nilai uji, URL contoh, atau status tagihan dari halaman ini sebagai data pelanggan. Sambungkan API billing dan URL portal setelah pola redirect PPPoE disetujui.
