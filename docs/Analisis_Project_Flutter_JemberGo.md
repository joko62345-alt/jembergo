# Analisis Project Flutter JemberGo

Analisis ini berfokus pada project Flutter di `C:\Project Mobile\mobile_app_pariwisata`, dengan pemeriksaan rute API Laravel di project backend untuk mencocokkan kontrak endpoint. Pemeriksaan dilakukan tanpa mengubah, menambah, atau menghapus kode.

## Ringkasan pemeriksaan teknis

- `flutter build apk --debug --no-pub` berhasil membuat APK debug.
- `flutter analyze --no-pub` menemukan 1 warning: import `flutter/foundation.dart` tidak digunakan di `lib/core/constants/app_constants.dart`.
- `flutter test --no-pub` berakhir dengan 87 test lolos dan 6 gagal.
- Beberapa test gagal karena mengharapkan halaman Home atau tab langsung tersedia, sedangkan aplikasi memulai melalui SplashPage dengan waktu tunggu lima detik.
- Test startup juga perlu memastikan plugin penyimpanan ditangani dengan baik pada lingkungan pengujian.

---

## 1. Keberhasilan Proyek — 15 poin

### Pengertian

Menilai apakah aplikasi memiliki tujuan jelas, fitur yang dapat digunakan, dapat dijalankan, dan tidak memiliki error utama.

### Implementasi

Aplikasi bernama JemberGo menyediakan:

- Beranda wisata.
- Daftar artikel.
- Daftar dan pencarian destinasi.
- Peta destinasi.
- Pemesanan tiket wisata.
- Pembayaran QRIS.
- Pengelolaan tiket dan perjalanan.
- Profil pengguna.
- Login, register, OTP, reset password, dan login Google.
- Pemilihan bahasa Indonesia atau Inggris.

Titik awal aplikasi berada di `lib/main.dart`. Aplikasi menjalankan `PariwisataApp`, membuka splash, memulihkan sesi dan bahasa, lalu menampilkan halaman utama.

### Lokasi file

- Titik awal: `lib/main.dart`
- Konfigurasi root aplikasi: `lib/app.dart`
- Rute aplikasi: `lib/core/routes/app_routes.dart`
- Konstanta dan alamat API: `lib/core/constants/app_constants.dart`
- Splash: `lib/presentation/pages/splash/splash_page.dart`
- Beranda: `lib/presentation/pages/home/home_page.dart`
- Jelajah: `lib/presentation/pages/destination/explorer_page.dart`
- Peta: `lib/presentation/pages/map/map_page.dart`
- Pemesanan: `lib/presentation/pages/booking/booking_page.dart`
- Pembayaran: `lib/presentation/pages/booking/payment_page.dart`
- Tiket: `lib/presentation/pages/ticket/my_ticket_page.dart`

### Potongan kode

Kode penjalankan aplikasi di `lib/main.dart`:

```dart
void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const PariwisataApp());
}
```

Alamat API default di `lib/core/constants/app_constants.dart`:

```dart
static const apiBaseUrl = String.fromEnvironment(
  'API_BASE_URL',
  defaultValue: 'https://jembergo.my.id/api/v1',
);
```

### Alur kerja

1. Flutter memanggil `main()`.
2. `PariwisataApp` membuat `MaterialApp`.
3. `SplashPage` memulihkan sesi autentikasi.
4. `SplashPage` memulihkan pilihan bahasa.
5. Setelah splash selesai, `MainNavigationPage` ditampilkan.
6. Halaman beranda memuat destinasi, artikel, lokasi pengguna, dan pengingat tiket.
7. Jika pemuatan data gagal, halaman menampilkan pesan error beserta opsi mencoba kembali.

### Bukti implementasi

Bukti dapat ditunjukkan melalui:

- Splash JemberGo.
- Beranda dan daftar artikel.
- Halaman Jelajah beserta pencarian dan filter.
- Detail destinasi.
- Peta dan estimasi rute.
- Pemesanan dan pembayaran.
- E-ticket.
- Profil dan perubahan bahasa.

### Status penilaian

**Terpenuhi sebagian.**

Alasan:

- APK debug berhasil dibangun.
- Struktur aplikasi dan fitur utama telah tersedia.
- 6 dari 93 test widget/service gagal.
- Masih ada satu warning analyzer.
- Pengujian ini belum membuktikan aplikasi telah dijalankan langsung pada perangkat dengan koneksi backend aktif.

### Saran perbaikan

- Sesuaikan test agar menunggu atau memajukan waktu splash.
- Atur mock plugin penyimpanan yang dibutuhkan saat startup.
- Hapus import yang tidak digunakan.
- Perbarui `README.md` agar berisi tujuan aplikasi, cara instalasi, dan cara menjalankan.
- Uji aplikasi pada Android secara langsung terhadap server API aktif.

---

## 2. Autentikasi — 20 poin

### Pengertian

Autentikasi memeriksa identitas pengguna saat login, registrasi, login Google, verifikasi OTP, dan pemulihan password.

### Implementasi

Halaman login memvalidasi:

- Email harus berisi `@`.
- Password minimal 8 karakter.

Halaman register memvalidasi:

- Nama hanya berisi huruf dan spasi.
- Nomor telepon sesuai pola Indonesia.
- Email mengandung `@`.
- Password minimal 8 karakter.

Registrasi diakhiri dengan verifikasi OTP. Pemulihan password juga menggunakan OTP dan reset token.

### Lokasi file

- Login: `lib/presentation/pages/auth/login_page.dart`
- Register: `lib/presentation/pages/auth/register_page.dart`
- OTP: `lib/presentation/pages/auth/otp_verification_page.dart`
- Lupa password: `lib/presentation/pages/auth/forgot_password_page.dart`
- Proses autentikasi: `lib/data/services/auth_service.dart`
- Cache profil: `lib/data/services/auth_user_cache.dart`
- Rute autentikasi: `lib/core/routes/app_routes.dart`
- Endpoint backend: `routes/api.php`

### Potongan kode

Proses login di `lib/data/services/auth_service.dart`:

```dart
final response = await _api.post(
  '/auth/login',
  body: {
    'email': email.trim().toLowerCase(),
    'password': password,
    'device_name': AppConstants.appName,
  },
);
return _setSession(response, rememberMe: rememberMe);
```

Penyimpanan sesi di `_setSession`:

```dart
if (rememberMe) {
  await _storage.write(_tokenKey, token);
  try {
    await _userCache.write(user);
    await _storage.delete(_legacyUserKey);
  } on Exception {
    await _storage.delete(_tokenKey);
    rethrow;
  }
}
```

### Alur kerja

1. Pengguna memasukkan data pada form.
2. Form menjalankan validator.
3. UI memanggil `AuthService`.
4. `AuthService` mengirim data ke endpoint Laravel melalui `ApiService`.
5. Untuk register:
   - Aplikasi mengirim data register.
   - Server mengirim OTP.
   - Aplikasi membuka `OtpVerificationPage`.
   - OTP dikirim ke `/auth/register/verify`.
6. Untuk login:
   - Server mengembalikan token dan data pengguna.
   - Token disimpan di `flutter_secure_storage` apabila “Ingat Saya” aktif.
   - Profil pengguna dicache pada SQLite.
   - `_accessToken` dan `currentUser` diperbarui dalam memori.
7. Saat aplikasi dibuka kembali, `restoreSession()` memulihkan token dan profil cache.
8. Logout mengirim permintaan DELETE ke server, lalu menghapus token dan cache lokal.

### Pengelolaan token

- Token disimpan pada secure storage dengan nama kunci `jembergo_access_token`.
- Profil pengguna disimpan pada SQLite.
- Endpoint yang memerlukan autentikasi menerima header `Authorization: Bearer <token>`.
- Jika pengguna tidak memilih “Ingat Saya”, sesi lokal dibersihkan.
- Logout membatalkan token pada server dan menghapus cache lokal.

### Bukti implementasi

Dapat ditunjukkan:

- Validasi email dan password.
- Registrasi dengan OTP.
- Login sebagai tamu atau akun.
- Login Google pada platform Android/iOS.
- Pemulihan password melalui OTP.
- Logout.
- Pemulihan akun setelah aplikasi dibuka kembali.

### Status penilaian

**Terpenuhi.**

Catatan:

- Tombol Google pada halaman register menampilkan fitur belum tersedia.
- Login Google tersedia pada halaman login.
- Pengujian layanan autentikasi mencakup register, OTP, login Google, reset password, dan cache profil.

### Saran perbaikan

- Pastikan Server Client ID, SHA-1, dan konfigurasi OAuth Android sudah benar.
- Tambahkan pengujian UI untuk login dan register.
- Uji skenario token kedaluwarsa.
- Jika tombol Google pada halaman register tetap ditampilkan, arahkan ke login Google atau sembunyikan tombol tersebut.

---

## 3. Penerapan OOP — 15 poin

### Pengertian

OOP mengelompokkan data dan perilakunya ke dalam class dan object agar kode lebih terstruktur, dapat digunakan kembali, dan mudah dipelihara.

### Implementasi

Project memisahkan:

- Model data.
- Widget/UI.
- Service jaringan.
- Service penyimpanan lokal.
- Konfigurasi dan routing.

Model utama meliputi `User`, `Destination`, `Article`, `Booking`, `Payment`, dan `Ticket`.

### Lokasi file

- Model User: `lib/data/models/user.dart`
- Model Destination: `lib/data/models/destination.dart`
- Model Booking: `lib/data/models/booking.dart`
- Model Ticket: `lib/data/models/ticket.dart`
- Model Payment: `lib/data/models/payment.dart`
- Auth service: `lib/data/services/auth_service.dart`
- Cache authentication: `lib/data/services/auth_user_cache.dart`
- API service: `lib/data/services/api_service.dart`

### Potongan kode

Class model `User` di `lib/data/models/user.dart`:

```dart
class User {
  const User({
    required this.id,
    required this.name,
    required this.email,
    required this.username,
    required this.phone,
    this.role = 'CUSTOMER',
  });

  final String id;
  final String name;
  final String email;
  final String username;
  final String phone;
  final String role;
}
```

Interface cache dan implementasinya di `lib/data/services/auth_user_cache.dart`:

```dart
abstract interface class AuthUserCache {
  Future<User?> read();
  Future<void> write(User user);
  Future<void> clear();
}

class SqliteAuthUserCache implements AuthUserCache {
  const SqliteAuthUserCache();
}
```

Konversi JSON menjadi object:

```dart
factory User.fromJson(Map<String, dynamic> json) {
  final name = json['nama'];
  final email = json['email'];
  final id = json['id'];

  if (name is! String || email is! String || id == null) {
    throw const FormatException(
      'Data pengguna dari server tidak lengkap.',
    );
  }

  return User(
    id: id.toString(),
    name: name,
    email: email,
    username: email.split('@').first.replaceAll('.', ''),
    phone: json['no_hp'] is String ? json['no_hp'] as String : '',
    role: json['role'] is String ? json['role'] as String : 'CUSTOMER',
  );
}
```

### Penerapan konsep

#### Class dan object

Setiap entitas aplikasi direpresentasikan dalam class. Contohnya `Destination` dibuat dari respons endpoint `/destinasi`, kemudian dikirim ke halaman detail sebagai object.

#### Encapsulation

- Model memakai properti `final`.
- State halaman dikelola sebagai variabel privat, misalnya `_isLoading`.
- Field serta API klien disembunyikan di dalam service.
- Getter dan method digunakan untuk mengakses atau mengubah object dengan aturan tertentu.

#### Inheritance

Project menggunakan pewarisan bawaan Flutter:

- `StatefulWidget`
- `State<StatefulWidget>`
- `StatelessWidget`
- CustomPainter untuk dekorasi UI
- Exception melalui implementasi `Exception`

#### Polymorphism dan interface

`SqliteAuthUserCache` mengimplementasikan interface `AuthUserCache`. `AuthService` dapat menerima implementasi cache lain selama implementasi tersebut memenuhi interface yang sama.

Contoh manfaatnya terlihat pada test, ketika cache SQLite diganti dengan cache berbasis memori.

#### Model, Controller, Service, dan Repository

- Model tersedia secara nyata.
- Service tersedia secara nyata.
- Controller tidak dipisahkan sebagai folder Flutter; controller berada pada proyek Laravel.
- Repository bentuknya belum terpisah menjadi satu lapisan, tetapi interface seperti `AuthUserCache` sudah menerapkan abstraksi yang menyerupai repository.

### Alur kerja

1. Widget menerima tindakan pengguna.
2. Widget memanggil service yang sesuai.
3. Service mengirim atau memproses data.
4. Respons JSON dipetakan ke class model.
5. Widget menerima object atau daftar object.
6. Widget menampilkan data pada tampilan.

### Bukti implementasi

Untuk presentasi, tunjukkan:

- `User.fromJson()` mengubah JSON menjadi object.
- `User.toJson()` mengubah object menjadi Map.
- `Destination` membawa seluruh informasi destinasi.
- `Booking` membawa peserta dan data pemesanan.
- `SqliteAuthUserCache` mengimplementasikan `AuthUserCache`.

### Status penilaian

**Terpenuhi.**

### Saran perbaikan

- Dokumentasikan pemisahan `Page → Service → ApiService → Model`.
- Jika project makin besar, dapat ditambahkan repository terpisah untuk cache atau API.
- Tambahkan `copyWith` pada model lain yang sering diperbarui, selain `User` dan `Ticket`.

---

## 4. Local Storage — 15 poin

### Pengertian

Local storage menyimpan data pada perangkat agar dapat dibaca kembali tanpa selalu meminta data dari server.

### Implementasi

Project memakai:

- SQLite untuk cache profil autentikasi.
- `flutter_secure_storage` untuk token login.
- Shared Preferences untuk pilihan bahasa.
- Shared Preferences untuk status baca pengingat tiket.
- Penyimpanan dokumen aplikasi untuk foto profil.

Dependency yang digunakan tersedia di `pubspec.yaml`, antara lain `sqflite`, `flutter_secure_storage`, dan `shared_preferences`.

### Lokasi file

- SQLite profil: `lib/data/services/auth_user_cache.dart`
- Secure storage dan pemulihan sesi: `lib/data/services/auth_service.dart`
- Pilihan bahasa: `lib/data/services/language_preference_service.dart`
- Status baca pengingat tiket: `lib/data/services/ticket_reminder_read_service.dart`
- Foto profil: `lib/data/services/profile_photo_service.dart`
- Favorit dalam memori: `lib/data/services/favorite_destination_service.dart`

### Potongan kode SQLite

Pembuatan tabel pada `lib/data/services/auth_user_cache.dart`:

```dart
CREATE TABLE cached_auth_user (
  id TEXT PRIMARY KEY,
  nama TEXT NOT NULL,
  email TEXT NOT NULL,
  no_hp TEXT NOT NULL,
  role TEXT NOT NULL
)
```

Operasi tulis:

```dart
await database.transaction((transaction) async {
  await transaction.delete(_tableName);
  await transaction.insert(_tableName, user.toJson());
});
```

Operasi baca:

```dart
final database = await _database;
final rows = await database.query(_tableName, limit: 1);
if (rows.isEmpty) return null;
return User.fromJson(Map<String, dynamic>.from(rows.first));
```

Operasi hapus:

```dart
await database.delete(_tableName);
```

### Proses penyimpanan

#### Secure storage

Token disimpan ketika pengguna memilih “Ingat Saya”.

```dart
await _storage.write(_tokenKey, token);
```

Saat aplikasi dibuka kembali:

```dart
final token = await storage.read(_tokenKey);
```

Jika token ada dan cache profil ada, sesi dipulihkan.

#### Shared Preferences bahasa

Kode bahasa disimpan pada kunci `jembergo_language`.

```dart
await preferences.setString(
  _languageKey,
  supportedLocale.languageCode,
);
```

#### Shared Preferences pengingat tiket

Setiap customer memiliki kunci berdasarkan ID pengguna.

```dart
preferences.getStringList(
  '$_storageKeyPrefix$customerId',
);
```

`markAllRead()` menambahkan semua ID pengingat, mengurutkannya, lalu menyimpannya menggunakan `setStringList`.

#### Foto profil

`ProfilePhotoService`:

- Membaca foto dengan `getPhoto()`.
- Memilih foto dari galeri dengan `pickPhoto()`.
- Menyimpan file pada direktori dokumen aplikasi.
- Menghapus file dengan `removePhoto()`.

### Data yang belum disimpan secara persisten

Berikut belum tersimpan setelah aplikasi ditutup:

- Daftar favorit destinasi.

Favorit saat ini hanya disimpan pada `Map` statis dalam memori.

Daftar tiket disimpan dalam memori dan dimuat ulang dari server. Dengan demikian, penggunaan server tetap diperlukan untuk mendapatkan data terbaru.

### Bukti implementasi

Dapat ditunjukkan:

- Pilih bahasa lalu tutup dan buka aplikasi.
- Login dengan “Ingat Saya”, lalu buka aplikasi kembali.
- Tandai pengingat tiket sebagai dibaca.
- Pilih dan hapus foto profil.

### Status penilaian

**Terpenuhi.**

SQLite dan Shared Preferences benar-benar digunakan. Penyimpanan lokal berfungsi untuk cache, sesi, preferensi, dan file profil, tetapi bukan penyimpanan offline untuk seluruh data wisata.

### Saran perbaikan

- Tambahkan SQLite atau Shared Preferences untuk favorit destinasi.
- Simpan daftar tiket sebagai cache dengan penanda waktu sinkronisasi.
- Tambahkan mekanisme refresh cache jika server dapat diakses.
- Tambahkan test untuk proses baca, tulis, perbarui, dan hapus.

---

## 5. Navigation Widgets — 10 poin

### Pengertian

Navigation widget mengatur perpindahan pengguna antar halaman utama atau halaman detail.

### Implementasi

Aplikasi memakai curved bottom navigation dengan lima tab:

1. Beranda.
2. Jelajah.
3. Peta.
4. Tiket.
5. Profil.

Halaman utama menggunakan `IndexedStack` sehingga halaman yang dipilih ditampilkan berdasarkan indeks.

### Lokasi file

- Navigasi utama: `lib/presentation/pages/main_navigation_page.dart`
- Widget bottom navigation: `lib/presentation/widgets/bottom_navigation.dart`
- Rute bernama: `lib/core/routes/app_routes.dart`
- Halaman-halaman tujuan: `lib/presentation/pages/...`

### Potongan kode

`IndexedStack` di `lib/presentation/pages/main_navigation_page.dart`:

```dart
body: IndexedStack(
  index: _selectedIndex,
  children: [
    HomePage(...),
    ExplorerPage(...),
    const MapPage(),
    MyTicketPage(...),
    ProfilePage(key: _profilePageKey),
  ],
),
```

Bottom navigation:

```dart
bottomNavigationBar: AppBottomNavigation(
  selectedIndex: _selectedIndex,
  onSelected: _selectTab,
),
```

Daftar item navigasi:

```dart
CurvedNavigationBarPro(
  items: _items,
  currentIndex: selectedIndex,
  onTap: onSelected,
)
```

### Alur kerja

1. Pengguna menekan tab.
2. `_selectTab(index)` memperbarui `_selectedIndex`.
3. `setState()` membangun ulang halaman utama.
4. `IndexedStack` menampilkan child pada indeks yang dipilih.
5. Navigasi ke detail menggunakan `Navigator.push()` atau `Navigator.pushNamed()`.
6. Setelah logout atau pembayaran, aplikasi dapat membuka tab tertentu.

Contoh alur halaman detail:

- Beranda → Detail destinasi.
- Jelajah → Detail destinasi.
- Peta → Ringkasan destinasi → Detail destinasi.
- Tiket → Detail tiket → QR tiket atau kelola perjalanan.
- Profil → Edit profil atau informasi profil.

### Bukti implementasi

Dapat ditunjukkan:

- Lima tab pada bagian bawah aplikasi.
- Perpindahan antar tab tanpa rute bernama.
- Navigasi ke detail destinasi.
- Navigasi ke login/register.
- Navigasi kembali setelah pembayaran berhasil.

### Status penilaian

**Terpenuhi.**

Bottom navigation sudah diterapkan. Drawer tidak digunakan, tetapi penggunaan drawer tidak diwajibkan karena bottom navigation sudah memenuhi kriteria.

### Saran perbaikan

- Beri keterangan tombol semantik bagi pengguna screen reader.
- Perbaiki test agar menunggu selesai proses splash.
- Pastikan label tab berubah dengan bahasa yang dipilih.
- Hindari widget navigation yang terlalu padat pada layar yang sangat kecil.

---

## 6. REST API — 25 poin

### Pengertian

REST API memungkinkan aplikasi bertukar data dengan server menggunakan metode HTTP dan format JSON.

### Implementasi

`ApiService` menyediakan:

- GET.
- POST.
- PUT.
- DELETE.
- Unduhan byte untuk file PDF.

Token autentikasi dikirim dalam header:

```dart
Authorization: Bearer <token>
```

Respons JSON divalidasi dan pesan validasi Laravel diterjemahkan menjadi pesan Indonesia.

### Lokasi file

- Klien API: `lib/data/services/api_service.dart`
- Base URL: `lib/core/constants/app_constants.dart`
- Auth API: `lib/data/services/auth_service.dart`
- Destinasi: `lib/data/services/destination_service.dart`
- Artikel: `lib/data/services/article_service.dart`
- Pemesanan: `lib/data/services/booking_service.dart`
- Pembayaran: `lib/data/services/payment_service.dart`
- Tiket: `lib/data/services/ticket_service.dart`
- Kelola perjalanan: `lib/data/services/trip_management_service.dart`
- E-ticket PDF: `lib/data/services/ticket_pdf_service.dart`
- Estimasi rute OSRM: `lib/data/services/route_estimate_service.dart`
- Route Laravel: `routes/api.php`

### Potongan kode

Base URL:

```dart
static const apiBaseUrl = String.fromEnvironment(
  'API_BASE_URL',
  defaultValue: 'https://jembergo.my.id/api/v1',
);
```

Klien HTTP:

```dart
Future<Map<String, dynamic>> get(...)
Future<Map<String, dynamic>> post(...)
Future<Map<String, dynamic>> put(...)
Future<Map<String, dynamic>> delete(...)
```

Pengiriman token:

```dart
Map<String, String> _headers(String? token, {bool hasBody = false}) {
  return {
    'Accept': 'application/json',
    if (hasBody) 'Content-Type': 'application/json',
    if (token != null) 'Authorization': 'Bearer $token',
  };
}
```

### Endpoint yang ditemukan

#### GET

- `/destinasi`
- `/destinasi/{id}`
- `/artikel`
- `/auth/google/config`
- `/customer/profil`
- `/customer/pesanan`
- `/customer/destinasi/{id}/kuota`
- `/customer/pesanan/{id}/pembayaran`
- `/customer/pesanan/{id}/kelola`

#### POST

- `/auth/login`
- `/auth/register`
- `/auth/register/verify`
- `/auth/google`
- `/auth/google/verify`
- `/auth/otp/resend`
- `/auth/password/otp`
- `/auth/password/otp/verify`
- `/auth/password/reset`
- `/customer/destinasi/{id}/pemesanan`
- `/customer/pesanan/{id}/batal`
- `/customer/pesanan/{id}/pembayaran`
- `/customer/pesanan/{id}/kelola`
- `/customer/pesanan/{id}/perubahan/{change}/pembayaran`
- `/customer/tiket/{id}/ulasan`

#### PUT

- `/customer/profil`

#### DELETE

- `/customer/auth/token`
- `/admin/auth/token`

#### Unduhan

- `/customer/pesanan/{id}/e-ticket/pdf`

#### External API

Aplikasi juga menggunakan OSRM untuk estimasi rute melalui:

```text
https://router.project-osrm.org/route/v1/driving
```

### Metode yang tidak ditemukan

Metode **PATCH** tidak ditemukan pada `ApiService` dan tidak ditemukan pada route API Laravel yang diperiksa.

PATCH belum menjadi kekurangan jika semua fitur saat ini dapat dilakukan dengan GET, POST, PUT, dan DELETE.

### Alur kerja

1. Widget memanggil service.
2. Service menyusun path dan body.
3. Service memanggil `ApiService`.
4. `ApiService` menentukan base URL dan header.
5. HTTP client mengirim permintaan.
6. Permintaan diberi timeout 20 detik.
7. JSON respons di-decode.
8. Jika status bukan 2xx, `ApiException` dibuat.
9. Pesan server diterjemahkan atau diperjelas.
10. Service mengubah respons menjadi model.
11. Widget menampilkan data atau error.

Contoh respons pemesanan diproses menjadi object `Booking`, status pembayaran diproses menjadi object `Payment`, dan daftar pesanan diproses menjadi object `Ticket`.

### Bukti implementasi

Dapat ditunjukkan:

- Beranda memuat destinasi dari `/destinasi`.
- Artikel dimuat dari `/artikel`.
- Login mengirim POST ke `/auth/login`.
- Register mengirim POST ke `/auth/register`.
- Profil diperbarui dengan PUT `/customer/profil`.
- Logout mengirim DELETE token.
- Booking dan pembayaran menggunakan POST/GET.
- E-ticket dapat diunduh sebagai PDF.

Test mock API tersedia di `test/data/services/api_service_test.dart` dan `test/data/services/auth_service_test.dart`.

### Status penilaian

**Terpenuhi.**

Project menerapkan pertukaran data dengan server menggunakan GET, POST, PUT, dan DELETE. Tidak semua endpoint backend langsung diuji pada perangkat saat analisis ini dilakukan.

### Saran perbaikan

- Pastikan `API_BASE_URL` mengarah ke server aktif yang dapat dijangkau oleh emulator/perangkat.
- Tambahkan dokumentasi setiap endpoint beserta contoh respons.
- Tambahkan test end-to-end untuk booking dan pembayaran.
- Tangani pesan server yang belum memiliki pemetaan bahasa Indonesia.
- Gunakan PATCH jika suatu endpoint backend benar-benar membutuhkan pembaruan parsial.

---

# Tabel Rekapitulasi Penilaian

| Komponen | Bobot | Status implementasi | Bukti implementasi | Rekomendasi perbaikan |
|---|---:|---|---|---|
| Keberhasilan Proyek | 15 | Terpenuhi sebagian | APK debug berhasil dibuat; fitur utama tersedia; 87 test lolos; 6 test gagal; 1 warning analyzer | Perbaiki test splash/widget, bersihkan analyzer, uji aplikasi pada perangkat dengan API aktif |
| Autentikasi | 20 | Terpenuhi | Login, register, OTP, Google login, reset password, secure storage, SQLite cache | Lengkapi konfigurasi OAuth dan tambah test UI autentikasi |
| Penerapan OOP | 15 | Terpenuhi | Model, service, interface, inheritance widget, encapsulation, factory/fromJson, copyWith | Dokumentasikan alur Page–Service–API–Model |
| Local Storage | 15 | Terpenuhi | SQLite, secure storage, Shared Preferences, penyimpanan foto profil | Tambahkan penyimpanan persisten untuk favorit dan cache tiket |
| Navigation Widgets | 10 | Terpenuhi | Curved bottom navigation dengan lima tab dan navigasi detail melalui Navigator | Perbaiki test yang tidak menunggu splash dan pastikan aksesibilitas label |
| REST API | 25 | Terpenuhi | GET, POST, PUT, DELETE, Bearer token, timeout, parsing JSON, `ApiException` | Uji end-to-end pada server aktif dan dokumentasikan contoh respons |

**Total komponen: 100 poin.**

---

# Kesimpulan

Project JemberGo sudah memiliki implementasi yang cukup lengkap untuk demonstrasi. Keenam komponen utama telah ditemukan pada kode, meskipun tingkat kelengkapannya berbeda.

Bagian yang paling kuat adalah:

- Navigasi utama.
- Autentikasi lengkap.
- Pemisahan model dan service.
- Local storage.
- Integrasi REST API.
- Fitur booking, pembayaran, tiket, peta, dan profil.

Hal utama yang perlu diperbaiki sebelum presentasi adalah:

1. Menyelesaikan 6 test yang gagal.
2. Menghapus warning analyzer.
3. Memastikan test menunggu splash sebelum mencari halaman Home.
4. Menguji login dan pemesanan pada perangkat yang terhubung ke API produksi atau Laragon.
5. Memastikan konfigurasi Google OAuth benar.
6. Memastikan alamat `API_BASE_URL` dapat dijangkau oleh emulator atau perangkat fisik.

Project telah siap digunakan sebagai dasar presentasi dan laporan. Untuk demonstrasi, sebaiknya jalankan alur berikut:

1. Buka splash dan beranda.
2. Buka Jelajah dan Peta.
3. Buka detail destinasi.
4. Login atau register.
5. Buat pemesanan.
6. Tinjau pembayaran.
7. Buka tiket.
8. Unduh PDF atau tampilkan QR tiket.
9. Edit profil.
10. Ganti bahasa dan logout.

## Cara menjalankan project

Jalankan dari PowerShell:

```powershell
Set-Location 'C:\Project Mobile\mobile_app_pariwisata'
flutter pub get
flutter run
```

Untuk mengganti alamat backend saat menjalankan:

```powershell
flutter run --dart-define=API_BASE_URL=https://jembergo.my.id/api/v1
```

Untuk membangun APK debug:

```powershell
flutter build apk --debug
```
