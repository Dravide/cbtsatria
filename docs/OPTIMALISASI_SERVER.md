# Panduan Optimalisasi Server Production CBT Satria

Dokumen ini adalah panduan standar saat menyiapkan atau memindahkan aplikasi ke server baru sebelum pelaksanaan ujian skala sekolah/massal (1.000+ peserta serentak).

---

## 1. Prasyarat Sebelum Mematikan Server Lama

Pastikan seluruh data berikut sudah diamankan sebelum server lama dihentikan:

1. **Backup Database MySQL**
   ```bash
   mysqldump -h127.0.0.1 -P3307 -u"$DB_U" -p"$DB_P" --single-transaction --routines --triggers "$DB_N" > backup_cbt_$(date +%F).sql
   ```
2. **Backup Berkas Privat & Media**
   - Salin folder `storage/app/` (media soal, foto berita acara, tanda tangan pengawas, hasil ekspor) dan `public/storage/` (jika ada).
   - Simpan salinan file `.env` sebagai referensi konfigurasi.

---

## 2. Pengaturan Aplikasi Laravel (`.env` & Build)

Pastikan `.env` di server baru memakai driver Redis dan bcrypt rounds `10`:

```dotenv
APP_ENV=production
APP_DEBUG=false
BCRYPT_ROUNDS=10

CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
```

> **Mengapa `BCRYPT_ROUNDS=10`?**  
> Cost `12` memakan ~250–350 ms CPU murni per login. Saat 1.000+ siswa login serentak di pukul 07.00, CPU akan cepat jenuh. Cost `10` memangkas beban CPU login sekitar 4× lipat, dan akun lama dengan hash `$2y$12$` otomatis di-rehash ke `$2y$10$` saat login pertama berhasil.

Setelah `git pull origin main` dan mengatur `.env`, jalankan:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
npm install
npm run build
php artisan optimize:clear
php artisan optimize
```

Pastikan juga **Queue Worker** (`php artisan queue:work redis --sleep=3 --tries=3`) berjalan via Supervisor agar generate PDF massal, ekspor laporan, dan tugas AI tidak memblokir request web.

---

## 3. Tuning Kernel Linux (`sysctl`)

Naikkan antrean soket agar koneksi Nginx → PHP-FPM tidak pernah ditolak (`Resource temporarily unavailable`):

```bash
cat <<'EOF' > /etc/sysctl.d/99-cbt.conf
net.core.somaxconn = 65535
net.core.netdev_max_backlog = 16384
net.ipv4.tcp_max_syn_backlog = 16384
EOF

sysctl --system
```

---

## 4. Tuning PHP-FPM (`/www/server/php/83/etc/php-fpm.conf`)

Sesuaikan agar jumlah worker siaga langsung cukup untuk gelombang login pagi tanpa menunggu proses spawn bertahap, serta backlog soket menyamai kapasitas antrean:

```ini
listen = /tmp/php-cgi-83.sock
listen.backlog = 8192

pm = dynamic
pm.max_children = 300
pm.start_servers = 180
pm.min_spare_servers = 150
pm.max_spare_servers = 220
pm.max_requests = 1000
```

> **Catatan kapasitas RAM & CPU:**  
> Estimasi pemakaian RAM per worker PHP-FPM adalah ~40–60 MB (`300` worker ≈ 15–18 GB RAM). Jika server baru memiliki RAM lebih kecil (mis. 16 GB), turunkan `pm.max_children` ke `150–180` dan `pm.start_servers` ke `80–100`. Jika CPU yang mentok 100%, **jangan** menaikkan `pm.max_children` berlebihan karena justru memperparah perebutan CPU (*context switching*).

**Wajib restart PHP-FPM** setelah mengubah `sysctl` dan `listen.backlog`:

```bash
/etc/init.d/php-fpm-83 restart
```

---

## 5. Tuning PHP OPcache (`/www/server/php/83/etc/php.ini`)

Aktifkan OPcache agar PHP tidak mengompilasi ulang ratusan file Laravel di setiap request:

```ini
[Zend Opcache]
opcache.enable = 1
opcache.memory_consumption = 256
opcache.interned_strings_buffer = 32
opcache.max_accelerated_files = 80000
opcache.revalidate_freq = 3
opcache.fast_shutdown = 1
opcache.enable_cli = 1
opcache.jit_buffer_size = 128m
opcache.jit = 1205
```

*(Opsional: jika ingin nol `stat()` disk sama sekali, tambahkan `opcache.validate_timestamps = 0`. Konsekuensinya, setiap kali selesai `git pull`, **wajib** jalankan `/etc/init.d/php-fpm-83 restart` agar perubahan kode PHP terbaca.)*

---

## 6. Validasi Sebelum Ujian Dimulai

Jalankan seluruh pengecekan berikut sebelum hari-H:

```bash
# 1. Cek kernel backlog (harus 65535 dan 16384)
sysctl net.core.somaxconn net.core.netdev_max_backlog

# 2. Cek backlog aktif soket PHP-FPM (kolom Send-Q harus 8192, bukan 128/1024)
ss -xl | grep php-cgi-83.sock

# 3. Cek jumlah worker PHP-FPM siaga (harus >= 150)
ps aux | awk '/php-fpm: pool www/{c++} END{print "PHP-FPM workers:", c}'

# 4. Cek bcrypt rounds aktif di Laravel (harus 10)
php artisan tinker --execute="echo 'bcrypt_rounds=' . config('hashing.bcrypt.rounds') . PHP_EOL;"

# 5. Cek konfigurasi .env & cache Laravel
grep -E "^(APP_ENV|APP_DEBUG|BCRYPT_ROUNDS|CACHE_STORE|SESSION_DRIVER|QUEUE_CONNECTION)=" .env
ls -la bootstrap/cache/
```

---

## 7. SOP Hari-H & Triage Cepat Jika Terjadi Lag

### Kebiasaan Operasional Ruang
- Arahkan pengawas agar siswa **login bertahap per ruang** (selisih 1–2 menit), tidak menekan tombol Login bersamaan dalam satu detik.
- Ingatkan siswa untuk **tidak menekan F5 / refresh berulang kali** saat proses login atau simpan jawaban sedang berjalan (refresh membatalkan request di browser, tetapi PHP-FPM tetap menyelesaikan proses hashing/query di server).

### Snapshot Diagnosis Cepat (10 Detik)
Jika sewaktu-waktu terasa lambat, jalankan perintah ini di terminal server:

```bash
uptime
free -m
ss -xl | grep php-cgi-83.sock
ps aux | awk '/php-fpm: pool www/{c++} END{print "PHP-FPM workers:", c}'
tail -n 20 /www/wwwlogs/cbt.smpn1cipanas.sch.id.error.log
```

Panduan membaca hasil:
- **`Recv-Q` pada `ss -xl` tinggi / worker mentok `pm.max_children`, tapi CPU & RAM longgar:** naikkan `pm.max_children` sementara lalu reload `php-fpm-83`.
- **CPU > 90–100% tapi RAM longgar:** penyebabnya *CPU-bound* (lonjakan login bcrypt serentak atau OPcache mati); pastikan `opcache.enable=1`, `BCRYPT_ROUNDS=10`, `php artisan optimize` aktif, dan atur jeda login per ruang.
- **CPU & PHP-FPM normal tapi halaman tetap lambat:** cek query MySQL yang tertahan dengan:
  ```bash
  mysql -h127.0.0.1 -P3307 -u"$DB_U" -p"$DB_P" "$DB_N" -e "SHOW FULL PROCESSLIST;"
  ```
