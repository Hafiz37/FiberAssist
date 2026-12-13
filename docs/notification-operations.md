# Operasional notifikasi tiket

Perubahan status memakai `tiket_gangguan.status_tiket`. `IN_PROGRESS` dan `RESOLVED` mengantrekan WhatsApp dalam transaksi yang sama dengan riwayat perubahan. Nomor penerima berasal dari tiket, bukan input bebas petugas. Status `OPEN` tidak mengirim notifikasi tambahan secara default.

## Jalankan pada perangkat ini

Cukup jalankan dari folder proyek:

```sh
./run-local.sh
```

Dashboard berjalan di http://localhost:8080/FiberAssist/dashboard/ dan worker memeriksa antrean setiap 5 detik. Bila port 8080 sedang dipakai, launcher memilih port kosong sampai 8090 dan menampilkan alamatnya. Pilih port sendiri dengan `./run-local.sh start --port 8091`.

- Status: `./run-local.sh status`
- Hentikan dashboard dan worker: `./run-local.sh stop`
- Sesudah restart perangkat, jalankan `./run-local.sh` kembali.

Mode lokal memakai PHP dan database yang sudah terpasang; tidak membutuhkan Apache, sudo, cron sistem, atau App Secret untuk membuka dashboard. Server hanya mendengarkan koneksi loopback perangkat ini. Session login lokal terpisah dari Apache. Log tersedia di `logs/local-web.log`, `logs/local-worker.log`, dan `logs/local-runtime.log`. Data customer tetap berada pada database yang sama.

Untuk notifikasi keluar, perangkat harus menyala dan terhubung ke internet; kredensial serta template Meta tetap diperlukan. App Secret dan alamat callback HTTPS yang dapat dijangkau Meta diperlukan untuk webhook masuk dan status delivery. Tanpa konfigurasi webhook, dashboard tetap berjalan, tetapi konfirmasi delivered/read tidak akan diperbarui dari Meta. Server lokal tidak otomatis dibuka ke internet.

17 pemeriksaan HTTP pada mode lokal lulus, termasuk login, perubahan status, consent, dan penolakan akses file privat. Worker lokal sudah aktif. Pengiriman ke nomor customer tidak dilakukan saat pengujian.

## Deployment Apache opsional

Untuk instalasi yang belum memakai fitur ini, terapkan `database/migration_ticket_notifications.sql` sekali, kemudian `database/migration_notification_reliability.sql`. Untuk instalasi yang sudah memakai antrean, terapkan migrasi reliability dan migration_notification_consent.sql. Jalankan `php scripts/migrate_notifications.php` agar migrasi yang sudah diterapkan tidak diulang. Migrasi consent mengubah default izin menjadi 0 dan menambah metadata serta riwayat persetujuan; tidak menghapus data tiket.

Pemeriksaan 13 Desember 2026 menemukan Apache lokal memakai salinan dengan struktur lama di `/var/www/html/FiberAssist` (`api/`, `config/`, `includes/`, `dashboard/`). Folder kerja memakai `src/` dan `public/`. Mengubah folder kerja saja tidak memperbarui salinan Apache. Deploy struktur proyek beserta `.htaccess` yang sesuai sebagai satu kesatuan; jangan menyalin hanya file API karena path dependensinya berbeda. Skrip `sudo bash scripts/deploy_local.sh` membuat release di `/var/lib/fiberassist/releases/`, menyimpan salinan lama di `/var/backups/fiberassist/`, mempertahankan `.env` server jika tersedia, lalu mengalihkan Apache ke release baru. Skrip memeriksa HTTP sebelum memasang cron dan memulihkan salinan lama jika aktivasi gagal. Untuk deployment awal ini konfigurasi diambil dari `.env` folder kerja. `WA_APP_SECRET` wajib terisi sebelum menjalankan skrip. Hindari menjalankan `start.sh` untuk deployment ini: skrip lama tidak menangani direktori web yang sudah berupa direktori biasa.

Sesudah deployment, cek login, daftar tiket, perubahan status, dan webhook pada URL server yang benar. API tiket sekarang membutuhkan sesi Admin/CS; mutasi membutuhkan header `X-CSRF-Token` dari endpoint login/check. Cache JavaScript memakai versi baru agar dashboard mengirim token tersebut.

## Worker dan retry

Jalankan pemeriksaan tanpa mengirim pesan:

```sh
php scripts/process_notifications.php --check
```

Pasang cron satu menit sekali pada user yang dapat membaca konfigurasi dan mengakses database. Skrip deployment memasang `/etc/cron.d/fiberassist-notifications` dengan user `www-data`. Baris yang digunakan:

```cron
* * * * * www-data /usr/bin/php /var/www/html/FiberAssist/scripts/process_notifications.php >> /var/www/html/FiberAssist/logs/notifications.log 2>&1
```

Autostart API hanya mempercepat pengiriman pertama. Tanpa cron, retry terjadwal dan pekerjaan yang tertunda tidak terjamin diproses. Cron tidak dipasang oleh pengujian regresi. Worker memakai claim database dan lock per tiket untuk mencegah pengiriman bersamaan. Consent, status tiket terbaru, nomor penerima, dan jadwal retry diperiksa lagi sebelum pengiriman.

`PROCESSING` berarti pengiriman sedang dilakukan. Timeout yang hasilnya tidak pasti, atau worker yang berhenti setelah mulai mengirim, menjadi `UNKNOWN` (Perlu pemeriksaan), bukan dikirim ulang otomatis. Periksa log dan status di Meta sebelum tindakan manual. Tombol Kirim Ulang hanya menerima `FAILED` untuk notifikasi terakhir dan status tiket saat ini. Pesan yang sudah mulai dikirim tidak dapat ditarik kembali ketika petugas mengubah status berikutnya.

## WhatsApp dan batas penerapan

- Template yang dipakai: `tiket_diproses`, `tiket_selesai`, dan opsional `tiket_diterima`; bahasa `id`; satu parameter body berupa nomor tiket. Nama, bahasa, parameter, dan persetujuan template di akun Meta harus cocok. Catatan penanganan ikut pada pesan teks; template satu parameter belum menyertakannya.
- Pastikan kredensial WhatsApp aktif. Uji penerimaan nyata dengan nomor pengujian yang diizinkan sebelum memakai customer; pengujian otomatis tidak memanggil API Meta.
- Consent dicatat lewat **Detail Tiket → Catat persetujuan**. Petugas harus memasukkan sumber/bukti persetujuan customer. Waktu, petugas, dan setiap perubahan izin disimpan. Default baru adalah `0`; nilai lama `1` tanpa metadata tidak dianggap sebagai izin. Persetujuan berlaku untuk perubahan status berikutnya. Tombol **Cabut persetujuan** membatalkan pesan yang masih PENDING; pesan yang sudah dikirim tidak dapat ditarik.
- Webhook sekarang memverifikasi `X-Hub-Signature-256` terhadap body mentah dengan `WA_APP_SECRET` dari `.env`. Signature salah/tidak ada ditolak HTTP 403; secret belum dikonfigurasi menghasilkan HTTP 503 tanpa memproses pesan. Endpoint verifikasi GET tetap tersedia. Referensi: https://developers.facebook.com/docs/graph-api/webhooks/getting-started
- Balasan customer atas notifikasi selesai masih masuk ke mesin diagnosis. Tambahkan pengaitan balasan dengan tiket/CS bila ingin menyediakan konfirmasi “Sudah normal” atau “Masih bermasalah”.

## Pengujian

```sh
bash run_all_tests.sh
```

Runner memeriksa sintaks PHP/JavaScript, perilaku tampilan notifikasi, serta regresi API, antrean, dan webhook menggunakan database `fiberassist_test_<acak>` yang dibuat dan dihapus otomatis. User database pengujian membutuhkan izin CREATE/DROP DATABASE. Semua pengiriman disimulasikan; tiket dan nomor customer asli tidak digunakan. Runner berhenti dengan exit code nonzero bila pemeriksaan gagal.

## Status pelaksanaan 13 Desember 2026

- Migrasi reliability dan consent sudah diterapkan pada database lokal.
- Template `tiket_diproses` dan `tiket_selesai` sudah diajukan ke Meta. Periksa status terkini dengan `php scripts/check_whatsapp.php`; jalankan tanpa `--submit-templates` untuk pemeriksaan saja.
- Pengujian: 46 pemeriksaan backend, pemeriksaan dashboard/sintaks, dan 19 pemeriksaan HTTP pada server uji lokal lulus. Tidak ada WhatsApp dikirim; akun dan tiket sementara dibersihkan. Pemeriksaan routing Apache sebenarnya akan dijalankan kembali oleh skrip setelah aktivasi.
- Aktivasi Apache/cron belum berjalan dari sesi agen: perintah `sudo -n bash scripts/deploy_local.sh` ditolak oleh sistem karena membutuhkan kata sandi sudo. Salinan Apache lama dipertahankan.
- `WA_APP_SECRET` belum tersedia saat pemeriksaan. Isi sendiri pada `.env`; jangan menaruh App Secret di chat atau log. Nomor uji penerimaan nyata juga perlu ditentukan pengguna.

## Pembaruan konfigurasi webhook

`WA_APP_SECRET` sudah diisi pada `.env` lokal dan akses file dibatasi ke pemiliknya. Pengujian HTTP lokal dengan payload kosong menghasilkan HTTP 200 untuk signature yang sesuai, serta HTTP 403 untuk signature salah atau tidak ada. Pengujian ini memvalidasi implementasi lokal; kecocokan secret dengan aplikasi Meta perlu dibuktikan melalui webhook asli. Dashboard dan worker lokal tetap aktif. Pada pemeriksaan terakhir, kedua template masih PENDING; tidak ada pesan WhatsApp dikirim dalam pengujian ini.

## Perbaikan alur dari instalasi lama

Database perangkat memakai `message_logs.id`, `message_body NOT NULL`, status ENUM, dan belum memiliki indeks unik message_id. Migrasi kini menyesuaikan tabel tersebut di tempat, mempertahankan ID serta isi log lama. Pengujian regresi meniru struktur lama termasuk batasan NOT NULL.

Tiket `TKT-20261213-9526` sebelumnya berubah status melalui API lama tanpa riwayat maupun antrean notifikasi. Satu pesan Selesai dikirim ke nomor uji atas izin eksplisit pemiliknya dan dikonfirmasi DELIVERED oleh webhook Meta. Izin tersebut hanya untuk satu pesan; persetujuan untuk pengiriman berikutnya harus dicatat melalui Detail Tiket.

Gunakan dashboard http://localhost:8080/FiberAssist/dashboard/ yang bertanda **Versi notifikasi WhatsApp**. Dashboard Apache tanpa port 8080 masih merupakan salinan lama. Sebelum mengubah status, dashboard baru akan menjelaskan bila notifikasi tidak akan dikirim karena persetujuan belum tercatat.

Listener webhook khusus sekarang memakai port 8081 dan hanya membuka `/FiberAssist/api/webhook_wa.php`. Tunnel aktif: `https://lazy-gecko-98.loca.lt`; override callback WABA telah didaftarkan dan diverifikasi melalui API Meta. Dashboard tidak disajikan melalui tunnel tersebut. `run-local.sh` mengelola listener dan tunnel sesuai `.runtime/whatsapp-tunnel.json`. Karena alamat gratis localtunnel dapat berubah saat tersambung ulang, cocokkan alamat pada `logs/local-tunnel.log` dengan callback yang terdaftar. Jika berbeda, daftarkan alamat baru secara eksplisit menggunakan `scripts/connect_whatsapp_webhook.php --callback=...` setelah memverifikasi tujuan.
