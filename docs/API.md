# API Servolta

Semua endpoint (kecuali `POST /api/login`) memakai header `Authorization: Bearer <token>` dan mengembalikan JSON.
Kesalahan validasi: `422 { "message": "...", "errors": { "kolom": ["pesan"] } }`.

| Method | Endpoint | Keterangan | Akses |
| --- | --- | --- | --- |
| POST | `/api/login` | Masuk dengan `code` + `password`. `200 {token, token_type, expires_at, user}`; token berlaku **10 jam** (`AUTH_TOKEN_HOURS`) sejak masuk, lalu API membalas `401` | Publik (5x/menit per kode+IP) |
| POST | `/api/logout` | Keluar | Login |
| GET | `/api/me` | Pengguna saat ini + `permissions` | Login |
| PUT | `/api/me` | Ubah nama sendiri | Login |
| PUT | `/api/me/password` | Ganti kata sandi sendiri (`current_password`, `password`, `password_confirmation`) | Login |
| POST | `/api/logout-all` | Keluar dari semua perangkat | Login |
| GET | `/api/users` | Daftar pengguna yang boleh dikelola peminta (admin: semua; supervisor: staf di bawahnya) | `manage_users` |
| POST | `/api/users` | Tambah pengguna: `name`, `login_code` (kosong = dibuat acak), `employee_id` (opsional), `role`, `password` (min. 10), `is_active` | `manage_users` |
| PUT | `/api/users/{id}` | Ubah pengguna; `password` boleh kosong (tidak diganti). Sesi lama dicabut bila sandi/role berubah atau akun dinonaktifkan | `manage_users` |
| POST | `/api/users/{id}/unlock` | Buka kunci akun yang terkunci karena salah sandi berulang | `manage_users` |
| GET | `/api/login-attempts` | Riwayat percobaan masuk terbaru (maks. 200), filter `?success=0` atau `1` | `view_logs` (Admin) |
| DELETE | `/api/users/{id}` | Hapus pengguna (204). Akun sendiri tidak bisa diubah atau dihapus dari sini | `manage_users` |
| GET | `/api/overview` | `{faq, products, wiring, datasheet}` | Login |
| GET | `/api/products` | Daftar produk `{id, sku, name}` urut SKU | Login |
| POST | `/api/products` | Tambah produk (`sku`, `name`); SKU diubah ke huruf besar | `write_products` |
| PUT | `/api/products/{id}` | Ubah produk | `write_products` |
| DELETE | `/api/products/{id}` | Hapus produk beserta FAQ dan file-nya | `write_products` |
| PUT | `/api/products/{id}/specs` | Ganti spesifikasi: `{specs: [{label, value}]}` | `write_products` |
| POST | `/api/imports/sku` | Unggah `.xlsx`/`.csv` (multipart `file`); dianalisis, belum menyimpan produk. `201 {data: batch}` | `write_products` |
| GET | `/api/imports/{id}` | Ringkasan impor `{data: batch}` (hanya pemilik atau Admin) | `write_products` |
| GET | `/api/imports/{id}/rows` | Baris pratinjau, berhalaman: `?status=new\|same\|changed\|problem&warning=1&q=&per_page=10..200&page=` | `write_products` |
| PUT | `/api/imports/{id}/selection` | Pilih/lepas baris: `{selected, ids: [..]}` atau `{selected, status: new\|changed\|all}`; mengembalikan `{data: batch}` | `write_products` |
| POST | `/api/imports/{id}/commit` | Simpan baris terpilih ke produk; `{data: batch}` dengan `result {created, updated, skipped}` | `write_products` |
| DELETE | `/api/imports/{id}` | Batalkan pratinjau (204); produk tidak disentuh | `write_products` |
| GET | `/api/products/{id}/faqs` | FAQ produk | Login |
| POST | `/api/products/{id}/faqs` | Tambah FAQ (`question`, `answer`) | `write_faq` |
| PUT | `/api/faqs/{id}` | Ubah FAQ | `write_faq` |
| POST | `/api/faq-imports/preview` | Impor FAQ dari `.xlsx`/`.csv` (multipart `file`): membaca dan menganalisis, **tanpa menulis apa pun**. `200 {data: {filename, total_rows, counts, warnings, ignored_columns, has_suggestion_columns, rows, suggestion_counts, suggestion_warnings, suggestions}}` (`suggestions` = saran dari kolom CROSS/UP) | `write_faq` |
| POST | `/api/faq-imports/commit` | Simpan impor FAQ: berkas yang SAMA lagi + nomor baris terpilih (`new[]`, `changed[]`) dan kunci saran terpilih (`suggestions[]`, bentuk `baris:cross:urutan` / `baris:upsell:urutan`); dianalisis ulang terhadap database saat ini. `200 {data: {result: {created, updated, skipped, suggestions_created, suggestions_skipped}}}` | `write_faq` (+ `write_selling` bila `suggestions[]` terisi) |
| DELETE | `/api/faqs/{id}` | Hapus FAQ (204) | `write_faq` |
| GET | `/api/products/{id}/selling` | Saran upselling & cross selling produk, lengkap dengan `target {id, sku, name}` | Login |
| POST | `/api/products/{id}/selling` | Tambah saran: `type` (`upsell`/`cross`), `target_id`, `pitch` (maks. 1000) | `write_selling` |
| PUT | `/api/selling/{id}` | Ubah saran | `write_selling` |
| DELETE | `/api/selling/{id}` | Hapus saran (204) | `write_selling` |
| GET | `/api/products/{id}/wiring` | Daftar gambar wiring | Login |
| GET | `/api/wiring/{id}/file` | Isi gambar (biner, butuh token) | Login |
| POST | `/api/products/{id}/wiring` | Unggah gambar (multipart: `title`, `rev`, `file`) | `write_products` |
| DELETE | `/api/wiring/{id}` | Hapus gambar (204) | `write_products` |
| GET | `/api/products/{id}/datasheet` | `{specs: [[label, nilai]], documents: [...]}` | Login |
| GET | `/api/datasheet-documents/{id}/file` | Isi PDF (biner, butuh token) | Login |
| POST | `/api/products/{id}/datasheet-documents` | Unggah PDF (multipart: `title`, `rev`, `kind`, `file`) | `write_products` |
| DELETE | `/api/datasheet-documents/{id}` | Hapus dokumen (204) | `write_products` |

Hak akses (empat role: admin, spv, staff, intern):
- `write_faq`, `write_selling`, `write_products` (SKU, spesifikasi, wiring, datasheet): semua role kecuali intern. Intern hanya melihat.
- `view_logs`: hanya admin.
- `manage_users`: admin (semua role) dan spv (hanya staff dan intern).
- Label tampilan: `admin` = Admin, `spv` = Supervisor, `staff` = Staff, `intern` = Intern.
- FAQ tidak lagi punya kategori; satu FAQ adalah pasangan `question` dan `answer` milik satu produk.

Aturan saran: produk tujuan harus ada dan tidak boleh sama dengan produk asal; satu tujuan hanya sekali per jenis untuk produk yang sama.

## File
- Disimpan di disk `local` (privat, `storage/app/private`), tanpa URL publik.
- Gambar wiring: JPG, PNG, WebP, GIF, SVG, HEIC, BMP, TIFF, AVIF, maks. 15 MB. Diputar sesuai EXIF, metadata/GPS dibuang,
  sisi terpanjang dibatasi 2400 px. HEIC/TIFF/AVIF diubah ke JPG bila ekstensi Imagick terpasang; tanpa Imagick,
  HEIC/TIFF ditolak dengan pesan yang jelas.
- SVG ditolak bila berisi skrip, event handler, foreignObject, atau referensi luar.
- Datasheet: PDF saja, maks. 20 MB, isi diperiksa (`%PDF-`).
- Batas PHP harus dinaikkan: `upload_max_filesize=20M`, `post_max_size=25M`; di nginx `client_max_body_size 25m;`.

## Akun pertama di server
```bash
php artisan servolta:create-admin email@perusahaan.com --name="Nama Admin"   # sandi ditanyakan tanpa tampil
```
Bila email sudah ada, akun itu dijadikan Admin dan diaktifkan. Seeder akun uji tidak berjalan di produksi.

Rincian autentikasi: lihat `docs/AUTH.md`.

Bentuk `batch`: `{id, kind: "sku", filename, status: "preview"|"committed"|"discarded", expired, total_rows, counts: {new, same, changed, problem}, selected: {new, changed}, warnings, result, expires_at, created_at, committed_at}`.
Bentuk baris: `{id, line, sku, name, status, selected, existing_name, message, warning}`.
Kesalahan unggahan memakai bentuk validasi standar (`422`, `errors.file[0]`); aksi pada impor yang sudah disimpan/dibatalkan/kedaluwarsa dibalas `409`; simpan tanpa pilihan dibalas `422`. Penjelasan lengkap: `docs/IMPORT.md`.

Bentuk baris impor FAQ: `{line, sku, product_name, question, answer, status: "new"|"same"|"changed"|"problem", selected, existing_id, existing_answer, message, warning}`. Impor FAQ **tidak punya tabel penampung**; lihat `docs/IMPORT.md`.
