# Booster, diagnostik portal, dan batasnya

Sumber kebenaran: PRD R07/R02, `docs/MODULES.md`, `docs/API.md`. Dokumen ini mencatat kontrak yang benar-benar diimplementasikan.

## Booster (admin catalog, paid first)

- `booster_products` (per organisasi, kode unik): `code`, `name`, `download_kbps`, `upload_kbps`, `price_idr`, `duration_hours` (1–744), `available`.
- `booster_orders`: `status` ∈ `awaiting_payment | active | expired | cancelled`; menyimpan snapshot `price_idr`, `duration_hours`, `download_kbps`, `upload_kbps` milik produk saat dipesan; `invoice_id` menunjuk invoice `kind='booster'`.
- Katalog hanya dikelola admin (`boosters.read` / `boosters.manage`); pelanggan hanya bisa membaca produk yang `available` lewat portal.
- **Paid first**: pemesanan portal membuat invoice satu kali (`kind='booster'`, `amount_idr = harga booster`) dan order tetap `awaiting_payment` sampai invoice dilunasi lewat jalur pembayaran terverifikasi yang sudah ada (`payments/verify` atau TriPay checkout). `InvoiceSettlement::eligible` menolak invoice booster bila langganan tidak `active` atau tidak ada order `awaiting_payment` yang cocok; `InvoiceSettlement::allocate` memanggil `Boosters::paid`.
- Aktivasi: `status=active`, `starts_at = paid_at`, `expires_at = starts_at + duration_hours`. Bila sudah ada booster aktif untuk langganan yang sama, booster lama ditandai `expired` (satu booster efektif per langganan).
- Kedaluwarsa (`Boosters::reconcile`, `POST /api/v1/organizations/{organization}/subscriptions/{subscription}/boosters/reconcile`): order aktif dengan `expires_at <= now()` menjadi `expired` dan dicatat di audit (`booster.expired`). Reconcile juga mempromosikan order `awaiting_payment` yang invoice-nya sudah lunas.
- Kecepatan efektif (`Boosters::effective`) selalu dihitung dari **revisi produk dasar yang berlaku saat ini** (`products.current_revision`), bukan snapshot saat pembelian. Setelah booster berakhir, kecepatan kembali ke paket dasar terkini; selama booster aktif dipakai nilai maksimum antara paket dasar dan booster.
- Batasan: tidak ada penulisan ke perangkat/outbox provisioning; booster hanya merekam kebijakan efektif. Batas satu order `awaiting_payment` per langganan.

## Diagnostik portal

- `diagnostic_reports` menyimpan observasi sisi pelanggan: `network_path` (`wifi`/`cellular`, wajib), `ssid` (≤64), `signal_dbm` (−120..0), `speedtest_direction` (`download`/`upload`), `speedtest_bytes` (1..1e9), `speedtest_duration_ms` (100..120000), `speedtest_mbps` (dihitung server, 3 desimal), `notes` (≤500), `cpe_optics` (JSONB hasil baca bila tersedia, selain itu `null`) + `cpe_optics_reason`.
- Field di luar allowlist ditolak 422. Nilai speedtest harus berpasangan (bytes+durasi) dan dibatasi rentangnya.
- Setelah validasi input, portal memeriksa ulang binding otorisasi sebelum membaca. Pembacaan terjadi hanya jika `network.olt` terkonfigurasi HTTPS dengan kredensial eksplisit dan organisasi cocok, serta tepat satu `observed_network_bindings` aktif memetakan langganan ke serial ONU. Nilai konfigurasi/kredensial default tidak digunakan.
- Pembacaan memakai `OltReadOnly` yang GET-only: satu operasi adapter memeriksa daftar ONU terbatas pada dua OLT yang dikenal (maksimum 96 ONU per daftar), mencari serial unik, dan mengambil hanya `onu_rx_dbm`/`olt_rx_dbm` bertipe numerik. Tidak ada endpoint write, save, authorize, atau reboot.
- Jika konfigurasi tidak ada, hasil null dengan alasan `olt_not_configured`; jika serial tidak ditemukan/tidak unik atau binding aktif tidak tersedia, `onu_not_mapped`; kegagalan transport, timeout, data tidak valid, ONU offline, atau optik tidak tersedia menghasilkan `olt_read_failed`. Semua kondisi tetap membuat laporan HTTP 201. Tidak ada request OLT saat konfigurasi atau pemetaan tidak memenuhi syarat.
- `cpe_optics` memuat sumber `authorized_olt_read_only`, ID OLT, serial, timestamp observasi, dan hanya nilai optik yang tersedia. Ini adalah hasil baca adapter terotorisasi, bukan diagnosa atau kesimpulan penyebab.
- **Bukan diagnosis**: laporan tidak memuat kesimpulan penyebab; hanya observasi terbatas yang dilaporkan pelanggan.
- Akses selalu lewat binding portal aktif (`PortalAccess::binding`), dicek ulang setelah tulis; langganan/binding lain mendapat 404. Setiap laporan dicatat di audit (`portal.diagnostic_reported`).

## Rute

Portal (`/api/v1/me/portal/{binding}/services/{subscription}`):
- `GET booster-options`
- `GET booster-orders`, `POST booster-orders` (body `request_id` UUID, `booster_product_id`)
- `GET diagnostic-reports`, `POST diagnostic-reports`

Admin (`/api/v1/organizations/{organization}`):
- `GET booster-products`, `POST booster-products`, `PATCH booster-products/{product}`
- `GET booster-orders` (filter `state`, `subscription_id`)
- `POST subscriptions/{subscription}/boosters/reconcile`

## Permission

`boosters.read`, `boosters.manage` (owner mewarisi seluruh permission). Aksi tulis admin memakai `boosters.manage` dengan turunan granular `boosters.create/edit` dari pola `OrganizationAccess` yang sudah ada.

## Di luar cakupan

Penegakan kecepatan di NAS/queue dan kesimpulan penyebab otomatis tidak dilakukan di slice ini. Pembacaan optik bergantung pada data ONU yang memang disediakan facade OLT; perangkat nyata tidak disentuh oleh test.
