# Helpdesk dan notifikasi (M4.1)

Semua rute memakai `/api/v1/organizations/{organization}` dan sesi organisasi tervalidasi. Tiket dan notifikasi diotorisasi lagi pada objek serta cakupan anggota; identitas silang organisasi menghasilkan 404. Pesan adalah append-only.

## Rute dan izin
- `GET /tickets` (`helpdesk.read`; filter `state`, `assignee`, `subscription`, 50/halaman), `POST /tickets` (`customers.read` + `helpdesk.create`), `GET /tickets/{ticket}` dan `/history` (`helpdesk.read`).
- `POST /tickets/{ticket}/messages`, `/assign`, `/state` (`helpdesk.manage`); catatan `internal_note` juga perlu `helpdesk.internal`. Detail tiket menghilangkan catatan internal bagi pembaca tanpa izin internal. Penugasan harus anggota organisasi.
- `GET /notification-templates` (`notifications.read`), `PUT /notification-templates/{event}/{channel}` (`notifications.manage`), `POST /notifications/preview`, `POST /notifications` (`notifications.manage`), `GET /notifications`, `POST /notifications/{notification}/read`, `GET /notifications/{notification}/deliveries` (`notifications.read`).
- `notifications.manage` tidak menggantikan `notifications.read`; pemilik organisasi otomatis memperoleh seluruh izin.

## Status dan SLA
Transisi tiket: `open → assigned → in_progress → waiting → resolved → closed`; hanya `resolved` atau `closed` dapat dibuka kembali ke `open`. Setiap transisi mencatat state history dan audit dalam transaksi. Assignment pertama dari `open` menjadi `assigned`. SLA sejak pembuatan: urgent 1 jam respons/4 jam selesai; high 4/24; normal 24/72; low 72/120. `first_response_at` tercatat saat balasan staf non-internal pertama. SLA adalah timestamp target, bukan klaim diagnosis.

## Template dan pengiriman
Placeholder double-curly yang diizinkan: `customer_name`, `invoice_number`, `amount`, `due_date`; `amount` harus integer IDR non-negatif (maksimum 1.000.000.000.000). Nama lain ditolak 422; substitusi literal saja, tanpa evaluasi kode. Preview tidak menyimpan data. Inbox in-app adalah kanonis dan idempotensi menggunakan `(organization_id, dedup_key)`: replay memberi 200, notifikasi baru 201. Email/WA/FCM tidak dikirim jaringan oleh slice ini; kanal tanpa konfigurasi dicatat `skipped` dengan `channel not configured`. Kunci konfigurasi boolean tersedia melalui `NOTIFICATION_EMAIL_ENABLED`, `NOTIFICATION_WA_ENABLED`, `NOTIFICATION_FCM_ENABLED`.
