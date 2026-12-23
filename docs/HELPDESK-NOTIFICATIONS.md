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

## Lampiran tiket (privat)

- `ticket_attachments` menyimpan metadata lampiran (`filename` tersanitasi, `content_type` dari allowlist, `byte_size` 1–5 MB, `sha256`, `storage_key`, `visibility` customer/internal, `message_id` opsional, `uploaded_by`). File fisik disimpan di disk privat `local` (`ticket-attachments/<org>/<ticket>/<id>.<ext>`), bukan di public disk.
- Unggah: `POST /api/v1/organizations/{organization}/tickets/{ticket}/attachments` (multipart `file`, opsional `visibility`, `message_id`). `visibility=customer` butuh `helpdesk.reply`; `visibility=internal` butuh `helpdesk.manage` + `helpdesk.internal`. Ekstensi diizinkan: png, jpg/jpeg, webp, pdf, txt. Isi file diverifikasi terhadap magic bytes (png/jpeg/webp/pdf) atau UTF-8 tanpa NUL (txt); tidak cocok → 422.
- Daftar: `GET …/tickets/{ticket}/attachments` (butuh `helpdesk.read`, scope tiket sama dengan tiket); lampiran `internal` disembunyikan tanpa `helpdesk.internal`.
- Unduh: `GET …/ticket-attachments/{attachment}` → isi byte dengan `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store, private`; lampiran internal → 404 tanpa `helpdesk.internal`; tiket di luar scope atau org lain → 404.
- Setiap unggahan dicatat di audit (`helpdesk.attachment_stored`). Tidak ada endpoint ubah/hapus lampiran.

## Portal customer chat (2026-12-23)

Customers use `/api/v1/me/portal/{binding}/tickets` (list, create) and `/tickets/{ticket}` (detail) with `/tickets/{ticket}/messages` (post). Authorisation is the active portal binding; tickets are restricted to `customer_account_id` of that binding, so other customers' tickets return 404. `internal_note` rows are filtered from every portal response and a portal client cannot post them (422). A customer message on a resolved or closed ticket reopens it (`state=open`, history row, `helpdesk.state_changed` audit with `source=portal`). Reconnect/REST resync: call the ticket detail with `?after=<last seen ISO-8601 created_at>` to receive only newer messages; the response carries `server_time`. Portal ticket creation records `helpdesk.ticket_created` with `source=portal` and follows the same SLA due timestamps as staff-created tickets.

## External channel delivery (2026-12-23)

Channels `email`, `wa`, `fcm` stay `skipped` with `last_error='channel not configured'` unless both the channel flag and an endpoint URL are configured:

- `NOTIFICATION_EMAIL_ENABLED` / `NOTIFICATION_EMAIL_URL` / `NOTIFICATION_EMAIL_TOKEN`
- `NOTIFICATION_WA_ENABLED` / `NOTIFICATION_WA_URL` / `NOTIFICATION_WA_TOKEN`
- `NOTIFICATION_FCM_ENABLED` / `NOTIFICATION_FCM_URL` / `NOTIFICATION_FCM_TOKEN`
- `NOTIFICATION_HTTP_TIMEOUT` (seconds, default 5)

When configured, creating a notification attempts the delivery once synchronously through Laravel HTTP with `Accept: application/json`, `Idempotency-Key: <notification_id>:<channel>` and optional bearer token. Success records `state=sent`, `attempt_count+1`, `attempted_at`; HTTP 4xx/5xx or transport errors record `state=failed` with a sanitized `last_error` (`provider returned HTTP <status>` or `delivery failed: <exception class>` — never the URL or token). The canonical in-app inbox row and its `in_app` delivery are never rolled back or blocked by an external failure, and an already `sent` delivery is not resent.

Manual retry: `POST /api/v1/organizations/{organization}/notifications/{notification}/deliveries/{delivery}/retry` requires `notifications.manage`; it refuses `in_app` (422), returns 404 for unknown notification/delivery or cross-organization ids, and returns the refreshed delivery row. Audit events: `notification.delivery_sent`, `notification.delivery_failed`.

No provider credentials or service-account files live in this repository; WhatsApp remains an optional candidate channel. Tests use `Http::fake` and never reach the network.

