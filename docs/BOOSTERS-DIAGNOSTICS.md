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

- `diagnostic_reports` menyimpan observasi sisi pelanggan: `network_path` (`wifi`/`cellular`, wajib), `ssid` (≤64), `signal_dbm` (−120..0), `speedtest_direction` (`download`/`upload`), `speedtest_bytes` (1..1e9), `speedtest_duration_ms` (100..120000), `speedtest_mbps` (dihitung server, 3 desimal), `notes` (≤500), `cpe_optics` (selalu `null` dari portal) + `cpe_optics_reason`.
- Field di luar allowlist ditolak 422. Nilai speedtest harus berpasangan (bytes+durasi) dan dibatasi rentangnya.
- **Tidak ada pembacaan optik CPE/ONT dari portal**: `cpe_optics` null dengan alasan `authorized_olt_acs_read_not_invoked_from_portal`; pembacaan optik tetap memerlukan adaptor OLT/ACS terotorisasi.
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

Penegakan kecepatan di NAS/queue, pengiriman pembacaan optik OLT/ACS, dan kesimpulan penyebab otomatis tidak dilakukan di slice ini.
