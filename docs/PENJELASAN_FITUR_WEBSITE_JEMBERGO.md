# Panduan Singkat Fitur JemberGo

## Gambaran umum

JemberGo adalah aplikasi informasi wisata dan penjualan tiket destinasi di Jember.
Pengunjung dapat melihat informasi tanpa login, sedangkan pemesanan dan fitur
pengelolaan dibatasi menurut peran: **Customer**, **Admin Pariwisata**, dan
**Super Admin**. Website juga menyediakan API v1 untuk aplikasi mobile.

## Fitur menurut pengguna

### Pengunjung

- Melihat beranda, peta, daftar destinasi, detail fasilitas dan jenis tiket.
- Mencari destinasi berdasarkan nama, alamat, deskripsi, atau kategori.
- Membaca artikel, halaman tentang JemberGo, kebijakan privasi, dan persyaratan layanan.
- Mengunduh APK aplikasi mobile dari website.

### Customer

- Membuat akun menggunakan email dan OTP; tersedia juga login Google.
- Login, keluar, mengubah profil, dan memulihkan password lewat OTP email.
- Memesan tiket untuk grup (maksimal 10 peserta), memilih tanggal dan jenis tiket,
  serta melihat sisa kuota jika destinasi menerapkan kuota harian.
- Membayar dengan QRIS melalui gateway pembayaran yang dikonfigurasi.
- Melihat pesanan, tiket aktif, riwayat, dan mengunduh e-ticket sebagai PDF.
- Mengelola perjalanan yang sudah dibayar: mengubah tanggal dan/atau menambah peserta.
  Jika ada biaya tambahan, perubahan baru diterapkan setelah tagihan dibayar.
- Membatalkan pesanan hanya sebelum proses pembayaran dimulai dan memberi ulasan
  setelah tiket digunakan.

### Admin Pariwisata

Admin hanya dapat mengelola destinasi yang ditugaskan kepadanya. Fitur yang tersedia:

- Dashboard statistik transaksi, pendapatan, tiket terjual, dan tren bulanan.
- Mengaktifkan atau menonaktifkan kuota harian dan menentukan jumlahnya.
- Menjual tiket di loket dengan pembayaran tunai (termasuk hitung kembalian) atau QRIS.
- Mencari dan memverifikasi tiket menggunakan kode booking atau QR; tiket yang lolos
  pemeriksaan berubah menjadi **USED**.
- Melihat daftar pemesanan dan membuat laporan dengan filter tanggal/kanal, ekspor CSV,
  pratinjau cetak, atau unduhan PDF.
- Mengubah password akun.

### Super Admin

- Menambah, mengubah, menonaktifkan, mengarsipkan, dan memulihkan destinasi.
- Mengatur foto utama, galeri, fasilitas, jam operasional, kuota, serta jenis dan harga tiket.
- Membuat dan menghapus akun Admin Pariwisata serta melihat data customer.
- Menulis, mengubah, menerbitkan sebagai draft/published, dan menghapus artikel.
- Melihat laporan seluruh destinasi; laporan dapat difilter, dicetak, atau diunduh sebagai
  CSV/PDF.

## Alur pemesanan dan tiket

1. Customer memilih destinasi, tanggal kunjungan, peserta, dan jenis tiket. Sistem
   memeriksa data peserta, duplikasi pemesanan, jam operasional, dan kuota.
2. Sistem menyimpan pesanan **PENDING** beserta rincian tiket dan tagihan. Batas
   pembayaran awal adalah dua jam.
3. Setelah pembayaran QRIS dikonfirmasi Midtrans, webhook memperbarui status menjadi
   **PAID** dan menerbitkan satu QR terenkripsi untuk seluruh grup.
4. Pada hari kunjungan, admin memeriksa kode booking/QR, status pembayaran, tanggal,
   destinasi, dan jam operasional. Tiket aktif berubah menjadi **USED** setelah diverifikasi.
5. Setelah kunjungan, customer dapat mengirim satu ulasan untuk tiket yang telah digunakan.

Pesanan yang belum dibayar dan tiket yang melewati tanggal/jam kunjungan akan
kedaluwarsa. Pekerjaan terjadwal di aplikasi berjalan setiap menit; lingkungan produksi
perlu menjalankan Laravel Scheduler agar proses otomatis ini bekerja.

## Peta kode untuk mulai belajar

Urutan sederhana untuk menelusuri fitur adalah **route → controller → model/service → view**:

- `routes/web.php` — halaman website dan rute berdasarkan peran pengguna.
- `routes/api.php` — endpoint API v1 untuk aplikasi mobile.
- `app/Http/Controllers/` — alur halaman, autentikasi, pemesanan, pembayaran,
  verifikasi, laporan, dan pengelolaan data.
- `app/Http/Controllers/Api/V1/` — autentikasi dan data API mobile. API customer/admin
  memakai token dan pemeriksaan peran.
- `app/Models/` — representasi data dan relasi database, seperti destinasi, pemesanan,
  pembayaran, tiket, serta ulasan.
- `app/Services/BookingTicketService.php` — penerbitan QR tiket setelah pembayaran lunas.
- `app/Services/PaymentGateway/` — antarmuka gateway, implementasi Midtrans, dan gateway demo.
- `app/Http/Middleware/` — pembatasan akses halaman web dan endpoint API.
- `resources/views/` — halaman Blade website, dikelompokkan ke `public`, `customer`,
  `admin`, dan `superadmin`.
- `database/migrations/` — struktur dan perubahan tabel database.
- `bootstrap/app.php` — pemasangan route/middleware, format error API, dan jadwal tugas otomatis.

Komentar tambahan pada route dan alur backend menjelaskan tanggung jawab bagian-bagian
penting tersebut. Komentar tidak ditambahkan pada setiap baris agar kode tetap mudah dibaca.
