# Menjalankan FiberAssist lokal

Jalankan dari folder proyek:

```bash
./start.sh
./run-local.sh status
```

Buka alamat dashboard yang ditampilkan. Launcher menjalankan dashboard, worker notifikasi, dan listener webhook khusus. Untuk berhenti:

```bash
./run-local.sh stop
```

## WhatsApp melalui Cloudflare

Konfigurasi lokal `.runtime/whatsapp-tunnel.json` dengan `"provider": "cloudflare"` mengaktifkan tunnel Cloudflare. Diperlukan PHP, Python 3, `cloudflared`, database yang sudah dikonfigurasi, dan kredensial WhatsApp di `.env`.

Tunnel hanya mengekspos `/FiberAssist/api/webhook_wa.php`. Dashboard tidak dibuka ke internet. Launcher mendaftarkan URL baru ke Meta memakai konfigurasi WABA dan verify token yang sudah tersedia. Pendaftaran yang gagal dicoba kembali setiap 15 detik.

Alamat Quick Tunnel berubah ketika tunnel dimulai ulang. Tunggu `Registrasi webhook Meta: registered` pada `./run-local.sh status` sebelum mengirim `HALO` ke nomor bot. Status ini menunjukkan pendaftaran berhasil; pengiriman dan balasan pesan tetap perlu diuji dari WhatsApp. Quick Tunnel membutuhkan proses lokal tetap berjalan dan tidak menjamin uptime.

Jangan memakai URL Localtunnel lama dari dokumentasi historis. URL aktif ditampilkan pada perintah status. Konfigurasi Localtunnel sebelumnya disimpan di `.runtime/whatsapp-tunnel-before-cloudflare.json` saat migrasi lokal.

## Jika bot tidak membalas

```bash
./run-local.sh status
tail -30 logs/local-tunnel.log
tail -30 logs/cloudflare.log
tail -30 logs/local-web.log
php scripts/check_whatsapp.php
```

`registration_failed` berarti pendaftaran callback ke Meta belum berhasil; periksa log tunnel dan koneksi internet. Pemeriksaan `check_whatsapp.php` membaca konfigurasi/template tanpa mengirim pesan WhatsApp.

Panduan notifikasi: [docs/notification-operations.md](docs/notification-operations.md).
