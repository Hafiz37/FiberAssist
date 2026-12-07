# Catatan Use Case FiberAssist

Use Case Diagram FiberAssist — Ringkas
Mermaid flowchart merepresentasikan use case UML pada tingkat tujuan pengguna.
Aktor berada di luar batas sistem; bentuk stadium merepresentasikan use case.
Garis tanpa panah: asosiasi aktor. Panah putus-putus: include atau extend.
Relasi include dari UC01 ke UC10 menyatakan bahwa setiap diagnosis yang selesai
selalu menyajikan hasil dan solusi kepada pelanggan. Jika gangguan belum
teridentifikasi, hasilnya berupa diagnosis sementara dan arahan menghubungi CS.
Relasi extend dari UC02 ke UC01 menyatakan pembuatan tiket hanya dilakukan
ketika membutuhkan teknisi atau gangguan tidak teridentifikasi.
Login adalah prasyarat penggunaan dashboard, bukan include pada setiap fitur.
Admin dan CS memiliki akses operasional yang sama; administrasi khusus Admin.
Diagram memodelkan akses antarmuka, bukan audit otorisasi setiap endpoint API.

Cakupan lengkap setiap use case:
UC01: Mulai diagnosis, jawab pertanyaan gejala, terima hasil dan solusi,
serta ulang/reset sesi. Forward chaining adalah mekanisme internal.
Kanal diagnosis: WhatsApp dan simulator web.
UC02: Buat tiket otomatis jika membutuhkan teknisi atau tidak ada aturan cocok.
Pembuatan tiket merupakan perluasan bersyarat dari diagnosis.
UC03: Login dan logout akun dashboard.
UC04: Lihat statistik, daftar laporan diagnosis, dan detail laporan.
UC05: Lihat daftar/detail, cari/filter, ubah status, dan hapus tiket.
Status tiket: OPEN, IN_PROGRESS, RESOLVED.
UC06: Lihat, cari, dan hapus riwayat sesi diagnosis.
UC07: Lihat, tambah, dan hapus akun pengguna Admin/CS.
UC08: Lihat, tambah, ubah, dan hapus gejala, kerusakan beserta solusi,
serta aturan diagnosis.
UC09: Lihat dan ubah konfigurasi integrasi WhatsApp.
UC10: Sajikan hasil diagnosis dan rekomendasi solusi sebagai bagian wajib
dari penyelesaian diagnosis UC01.
Teknisi belum menjadi aktor karena belum berinteraksi langsung dengan aplikasi.
Sumber: src/includes/ForwardChaining.php, src/api/, public/dashboard/js/app.js.
