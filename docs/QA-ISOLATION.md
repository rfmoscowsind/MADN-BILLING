# Isolir QA

Halaman admin Isolir tersedia hanya saat BILLING_SIMULATION=true di lingkungan lokal atau testing. QA_ISOLATION_TEST_SUBSCRIPTION_ID menunjuk satu subscription fixture yang boleh dijalankan. Backend menolak ID lain.

Uji H+2 mengatur tanggal simulasi ke jatuh tempo +2, lalu menjalankan QaCycle dan status DNS simulasi. Uji bayar & buka membuat checkout lokal sintetis. Callback bertanda tangan menyelesaikan pembayaran QA dan mencatat pemulihan. Invoice, pembayaran manual, dan tanggal langganan tidak berubah. Reset membersihkan qa_scenarios, sementara qa_isolation_events mempertahankan audit.

Halaman ini belum menulis ke MikroTik. Uji RouterOS memerlukan writer berlingkup sempit, address-list dan firewall walled garden yang sudah ditinjau, pembacaan kembali status, serta pemulihan yang diuji pada akun lab. Jangan menganggap status simulasi sebagai status jaringan.

Jalankan di database QA terisolasi:

    php artisan migrate --force --path=database/migrations/2027_01_02_110000_qa_isolation_events.php
    BILLING_SIMULATION=true php scripts/qa-isolation.php
