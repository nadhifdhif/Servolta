# Impor SKU dari Excel / CSV

Mengisi tabel `products` dari berkas daftar SKU (kolom **SKU** dan **Nama Produk**) lewat pratinjau,
bukan lewat penulisan langsung. Tidak ada yang tersimpan sebelum tombol **Simpan** ditekan.

## Alur

```
unggah  ->  baca & bandingkan  ->  pratinjau (tersimpan di import_batches / import_rows)
        ->  centang baris  ->  Simpan (satu transaksi)  ->  ringkasan
```

1. `POST /api/imports/sku`: berkas dibaca, tiap baris diberi status, hasilnya disimpan di tabel penampung.
   Tabel `products` **belum disentuh**.
2. Pratinjau (`GET .../rows`) dan pilihan (`PUT .../selection`) disimpan di server, dan yang disimpan adalah isi
   di server, bukan kiriman browser. (Halaman Impor di frontend belum memulihkan pratinjau yang sedang dibuka
   bila halaman dimuat ulang: ulangi dari unggah; pratinjau lama hilang sendiri setelah 24 jam.)
3. `POST .../commit` menulis baris terpilih ke `products` dalam satu transaksi, lalu menandai batch `committed`.

## Berkas

- `.xlsx` atau `.csv` (CSV: pemisah koma, titik koma, tab, atau `|` dikenali otomatis; UTF-8, UTF-8 dengan
  BOM, UTF-16, dan Windows-1252 dikenali). `.xls` dan `.xlsm` (makro) ditolak.
- Hanya **sheet pertama yang tampil** yang dibaca; hanya nilai sel (rumus/gaya diabaikan).
- Judul kolom dicari di 20 baris pertama (boleh ada judul laporan di atas tabel), tanpa peduli huruf
  besar-kecil dan urutan kolom. SKU: `SKU`, `Kode`, `Kode SKU`, `Kode Barang`, `Kode Produk`. Nama: `Name`,
  `Nama`, `Nama Barang`, `Nama Produk`. Kolom lain diabaikan. Baris yang SKU dan namanya kosong dilewati.
- Baris tersembunyi oleh filter Excel **tetap terbaca** (yang tersembunyi hanya tampilannya).
- Format kolom SKU sebaiknya **teks**: SKU berupa angka murni (mis. `000123`) bisa kehilangan nol di depan
  oleh Excel sebelum berkas sampai ke aplikasi.

## Status baris

| Status | Arti | Dipilih otomatis |
|---|---|---|
| `new` (Baru) | SKU belum ada di database | ya |
| `same` (Sama) | SKU ada dan namanya sama (spasi berlebih diabaikan, huruf besar-kecil dibedakan). Termasuk duplikat persis dalam berkas | tidak, tidak bisa dipilih |
| `changed` (Berubah) | SKU ada tetapi namanya berbeda (nama lama tampil di pratinjau) | tidak; harus dicentang |
| `problem` (Bermasalah) | Tidak bisa diimpor: SKU/nama kosong, SKU tidak sesuai aturan, SKU > 50 atau nama > 300 karakter, SKU kembar dengan nama berbeda | tidak, tidak bisa dipilih |

Aturan SKU dan nama sama dengan form Tambah SKU (`ProductRequest`): SKU huruf besar, hanya huruf, angka, titik,
garis bawah, strip, dan garis miring. Pencocokan dengan database tidak peka huruf besar-kecil pada SKU.

**Peringatan** (bukan penolakan) pada baris baru: SKU mirip SKU lain (`BRD-001` vs `BRD-0001`) atau nama sama
dengan produk lain.

## Saat menyimpan

Setiap baris terpilih diperiksa ulang terhadap database saat itu: SKU baru yang ternyata sudah dibuat orang lain,
produk "berubah" yang sudah dihapus, atau namanya sudah sama **dilewati** (dihitung di `skipped`), tidak menimpa
dan tidak menimbulkan galat. Dua penyimpanan bersamaan pada batch yang sama dicegah dengan kunci baris.

## Batas dan pengaturan (`.env`)

| Variabel | Bawaan | Arti |
|---|---|---|
| `IMPORT_MAX_ROWS` | 5000 | Baris data maksimal per berkas |
| `IMPORT_MAX_KB` | 5120 | Ukuran berkas maksimal (KB) |
| `IMPORT_PREVIEW_HOURS` | 24 | Pratinjau yang lebih tua tidak bisa disimpan; unggah ulang |

PHP juga membatasi unggahan lewat `upload_max_filesize` dan `post_max_size` di `php.ini` (bawaan 2 MB dan 8 MB).
Berkas 2.500 SKU hanya sekitar 50-100 KB, jadi aman.

## Izin dan kepemilikan

Izin `write_products` (Staff, Supervisor, Admin; Intern tidak). Impor hanya bisa dilihat dan disimpan oleh
pengunggahnya; Admin dapat melihat semuanya.

## Pembersihan

Batch lebih dari 30 hari dihapus oleh `php artisan model:prune` (barisnya ikut terhapus). Tambahkan ke penjadwal
(`routes/console.php`), bersama pembersihan riwayat masuk (lihat `docs/AUTH.md`):

```php
Schedule::command('model:prune', ['--model' => [\App\Models\LoginAttempt::class, \App\Models\ImportBatch::class]])->daily();
```

## Keamanan pembacaan berkas

`.xlsx` dibuka sebagai zip: setiap bagian XML dibatasi 10 MB setelah dibuka, deklarasi `DOCTYPE`/`ENTITY`
ditolak, entitas eksternal tidak dimuat (`LIBXML_NONET`), makro ditolak, dan jumlah baris dibatasi.
Nama berkas yang disimpan dibersihkan dari jalur dan karakter kontrol.

### Jenis berkas yang diterima

Hanya **`.xlsx` dan `.csv`**, dan yang dinilai adalah **isinya**, bukan hanya namanya (`App\Support\UploadGuard`,
dipakai oleh validasi unggahan impor SKU dan FAQ, lalu sekali lagi oleh pembaca berkas):

| Lapis | Aturan |
|---|---|
| Nama | Ekstensi akhir harus `xlsx`/`csv`. Bagian nama seperti `.php`, `.py`, `.sh`, `.exe`, `.html`, `.js` di mana pun ditolak (`data.php.csv`). Karakter kontrol/NUL ditolak. `.xls`, `.xlsm`, `.txt` ditolak |
| `.xlsx` | Harus berawalan tanda zip dan benar-benar zip berstruktur Excel (`[Content_Types].xml`, `xl/workbook.xml`). Entri bernama skrip/executable (`.php`, `.py`, `.sh`, `.exe`, `.js`, `.html`, ...), jalur `../`, atau isi > 200 MB setelah dibuka ditolak. Makro (`vbaProject.bin`) ditolak |
| `.csv` | Harus teks. Ditolak: awalan berkas biner (zip/Office, PDF, gambar, `MZ`, ELF, arsip, SQLite), byte NUL (kecuali UTF-16 ber-BOM), banyak karakter kontrol, awalan `#!` atau `<` (skrip/HTML/XML/PHP), dan jenis isi (libmagic) yang bukan teks |
| Tabel | Teks apa pun yang lolos (mis. kode Python tanpa `#!`) tetap ditolak karena tidak memuat kolom SKU/Nama atau SKU/QUESTION/ANSWER |

Berkas unggahan **tidak pernah disimpan di folder yang dapat diakses publik dan tidak pernah dijalankan**: server hanya membaca
nilai selnya lalu membuang berkas sementara. Sel yang berawalan `=`, `+`, `-`, atau `@` dibaca sebagai teks biasa dan tidak
pernah dievaluasi atau diekspor ulang.

---

# Impor FAQ dari Excel / CSV

Menambah dan memperbarui FAQ untuk produk yang **sudah terdaftar** (lewat Impor SKU atau form Tambah SKU).
Berbeda dengan impor SKU, impor FAQ **tidak menyimpan apa pun di server sebelum Simpan**: tidak ada tabel penampung,
tidak ada yang perlu dibersihkan atau dijadwalkan.

## Alur

```
1. Unggah berkas      -> POST /api/faq-imports/preview: server membaca dan menganalisis, membalas semua baris
                         (JSON), lalu selesai. Tidak ada yang ditulis.
2. Pratinjau          -> browser memegang daftar itu: halaman, pencarian, filter, dan centang dikerjakan di browser.
3. Simpan             -> POST /api/faq-imports/commit: browser mengirim BERKAS YANG SAMA + nomor baris yang dicentang.
                         Server membaca ulang berkasnya, menganalisis ulang terhadap database SAAT ITU, dan hanya
                         menulis baris terpilih yang statusnya masih sama dengan yang dilihat pengguna.
```

Server tidak pernah memercayai isi baris dari browser (hanya nomor barisnya), sehingga aturan dan pemeriksaan yang sama
berlaku. Penyimpanan dilakukan dalam satu transaksi; produk yang disentuh dikunci agar dua penyimpanan bersamaan tidak
menulis ganda.

## Berkas

- `.xlsx` atau `.csv` (aturan pembacaan, ukuran, dan batas baris sama dengan impor SKU).
- Judul kolom (huruf besar-kecil tidak berpengaruh, urutan bebas): **SKU** (`SKU`, `Kode`, `Kode Barang`, `Kode Produk`),
  **pertanyaan** (`QUESTION`, `Pertanyaan`), dan **jawaban** (`ANSWER`, `Jawaban`).
- Kolom opsional **`CROSS`** dan **`UP`** (juga `Cross Sell`/`Cross Selling`, `Up Sell`/`Upselling`) berisi **SKU produk tujuan**
  saran cross selling dan upselling untuk produk di kolom SKU baris itu. Lihat bagian "Saran upselling dan cross selling" di bawah.
  **`SUGGEST NAME`** (nama produk tujuan) hanya dipakai untuk memperingatkan bila namanya berbeda dari produk tujuan yang terdaftar.
- Kolom lain (mis. `NAME`) **diabaikan** dan ditampilkan di pratinjau sebagai "tidak diimpor".
- Satu baris = satu FAQ. Jawaban boleh berbaris-baris dalam satu sel; format barisnya dipertahankan (akhir baris dirapikan,
  baris kosong berturut-turut dibatasi satu).

## Status baris

| Status | Arti | Dipilih otomatis |
|---|---|---|
| `new` (Baru) | Produk ada, pertanyaan itu belum ada di FAQ produk tersebut | ya |
| `same` (Sama) | Pertanyaan ada dan jawabannya sama (selisih spasi/baris baru diabaikan, huruf besar-kecil dibedakan). Termasuk duplikat persis dalam berkas | tidak, tidak bisa dipilih |
| `changed` (Berubah) | Pertanyaan ada tetapi jawabannya berbeda (jawaban tersimpan dan jawaban berkas ditampilkan berdampingan) | tidak; harus dicentang |
| `problem` (Bermasalah) | SKU/pertanyaan/jawaban kosong, **SKU belum terdaftar**, pertanyaan > 500 atau jawaban > 5.000 karakter, pertanyaan tanpa huruf/angka, atau **pertanyaan yang sama muncul beberapa kali dengan jawaban berbeda** (semua kemunculannya diblokir) | tidak, tidak bisa dipilih |

**Pencocokan pertanyaan** memakai SKU + pertanyaan yang huruf besar-kecil, spasi, dan tanda bacanya diabaikan
(`Berapa garansinya?` = `berapa  garansinya ?`). Bila FAQ tersimpan punya beberapa pertanyaan setara, yang berjawaban
sama dianggap `same`; selain itu yang berid terkecil yang diperbarui. Baris `changed` memperbarui **pertanyaan dan jawaban**
sesuai berkas.

**Peringatan** (tidak menolak): jawaban persis sama dengan jawaban lain untuk pertanyaan berbeda, di berkas yang sama atau di
FAQ tersimpan milik produk itu. Biasanya tanda salah salin.

## Saran upselling dan cross selling (kolom CROSS dan UP)

Setiap SKU di kolom `CROSS` menjadi satu saran **cross selling**, setiap SKU di kolom `UP` satu saran **upselling**, untuk produk di
kolom SKU baris itu (muncul di tab Cross selling / Upselling produk tersebut). Aturan:

- Satu sel boleh berisi beberapa SKU, dipisah koma, titik koma, garis tegak, atau baris baru (maksimal 20 per sel).
- Saran dianalisis **terpisah dari FAQ**. FAQ-nya bermasalah (mis. pertanyaan kembar berjawaban beda) tidak memblokir sarannya, dan baris
  yang hanya berisi saran (pertanyaan dan jawaban kosong) sah serta tidak menghasilkan baris FAQ.
- Status saran: `new` (belum ada untuk produk itu; dipilih otomatis), `same` (sudah ada di database, atau kembar dalam berkas; dilewati),
  `problem` (SKU produk atau SKU tujuan **belum terdaftar**, tujuan **sama dengan produknya sendiri**, atau sel berisi > 20 SKU).
- Produk yang sama boleh menjadi cross **dan** upselling untuk produk yang sama (jenis berbeda = entri berbeda).
- **Pesan untuk customer** tidak ada di berkas, jadi dibuat otomatis dari nama produk tujuan, mis. "Kak, produk ini bisa dipadukan dengan
  NAMA (SKU). Mau sekalian kami bantu tambahkan ke pesanan?" (cross) atau "Kak, kalau ingin pilihan yang lebih tinggi, ada NAMA (SKU).
  Mau kami jelaskan perbedaannya?" (upselling). Staf dapat mengubahnya dari tab Upselling/Cross selling.
- Saran yang **sudah ada tidak pernah ditimpa**: pesan yang ditulis tangan tetap utuh.
- Peringatan (tidak menolak): bila baris hanya memuat satu SKU tujuan dan `SUGGEST NAME`-nya tidak cocok dengan nama produk tujuan.
- Simpan mengirim kunci `baris:jenis:urutan` (mis. `12:cross:1`, `12:upsell:2`) di `suggestions[]`; server menganalisis ulang dan hanya menulis
  yang masih `new`. Izin yang dibutuhkan untuk saran: `write_selling` (selain `write_faq`).

## Saat menyimpan

Baris dilewati (dihitung di `skipped`, bukan galat) bila sejak pratinjau keadaannya berubah: FAQ itu baru dibuat orang lain
(baris "baru" kini "berubah" atau "sama"), sudah diperbarui, atau sudah dihapus. Pekerjaan orang lain tidak ditimpa.
Menyimpan pilihan yang sama dua kali tidak menggandakan FAQ.

## Izin

`write_faq` (Staff, Supervisor, Admin; Intern tidak), ditambah `write_selling` bila ada saran yang disimpan. Pembatasan laju: pratinjau 20 per menit, simpan 10 per menit.
