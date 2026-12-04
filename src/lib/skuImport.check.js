import assert from 'node:assert/strict'
import { test } from 'node:test'
import {
  ImportFileError,
  MAX_FILE_BYTES,
  analyzeSkuRows,
  buildTemplateCsv,
  cleanSku,
  cleanText,
  decodeCsvBytes,
  detectColumns,
  detectDelimiter,
  extractRecords,
  formatCount,
  isSelectable,
  DEFAULT_PER_PAGE,
  PER_PAGE_OPTIONS,
  pageWindow,
  parseCsv,
  similarKey,
  statusTabs,
  validateImportFile,
} from './skuImport.js'

// Kasus-kasus di bawah SAMA dengan tes backend (SkuImportAnalyzerTest, SpreadsheetReaderTest):
// aturan kedua sisi harus tetap seragam.

const rec = (line, sku, name) => ({ line, sku: cleanSku(sku), name: cleanText(name) })
const existing = (map) => Object.entries(map).map(([sku, name], i) => ({ id: i + 1, sku, name }))

// ------------------------------------------------------------ pembersihan

test('cleanText: NBSP, karakter lebar-nol, baris baru, dan spasi berulang', () => {
  assert.equal(cleanText('  Kabel\u00A0USB \n\t 1   m\u200B '), 'Kabel USB 1 m')
  assert.equal(cleanSku(' brd-\u200B0001\u00A0'), 'BRD-0001')
  assert.equal(cleanText(' \u00A0\n '), '')
  assert.equal(cleanText(null), '')
})

test('similarKey: pemisah, huruf besar-kecil, dan nol di depan diabaikan', () => {
  for (const sku of ['BRD-0001', 'BRD-001', 'BRD1', 'brd 0001', 'BRD.01']) {
    assert.equal(similarKey(sku), 'BRD1', sku)
  }
  assert.notEqual(similarKey('BRD-0001'), similarKey('BRD-0010'))
  assert.notEqual(similarKey('BRD-0001'), similarKey('ESP-0001'))
  assert.equal(similarKey('A-0100'), 'A100')
})

// -------------------------------------------------------------------- CSV

test('parseCsv: koma, titik koma, tab, dan garis tegak', () => {
  for (const d of [',', ';', '\t', '|']) {
    const rows = parseCsv(`SKU${d}Nama Produk\nBRD-0001${d}Arduino Mega\nBRD-0002${d}Arduino Uno\n`)
    assert.deepEqual(rows[0], { line: 1, cells: ['SKU', 'Nama Produk'] }, JSON.stringify(d))
    assert.equal(rows[2].cells[1], 'Arduino Uno', JSON.stringify(d))
  }
})

test('parseCsv: CSV titik koma dengan koma di dalam nama tidak salah dibaca', () => {
  // Total koma (6) lebih banyak daripada titik koma (4), tetapi jumlah koma berubah-ubah per baris.
  const text =
    'SKU;Nama Produk\nBRD-0001;Kabel, USB, 1 meter, hitam, 2 buah\nBRD-0002;Adaptor 12V, 5A, 1 buah\nBRD-0003;Board\n'
  assert.equal(detectDelimiter(text), ';')
  const rows = parseCsv(text)
  assert.equal(rows[1].cells[1], 'Kabel, USB, 1 meter, hitam, 2 buah')
  assert.equal(rows[3].cells[0], 'BRD-0003')
  assert.equal(detectDelimiter('a;b\nc;d'), ';')
})

test('detectDelimiter: bila dua pemisah sama-sama konsisten, urutan prioritas: tab, titik koma, koma', () => {
  assert.equal(detectDelimiter('SKU;Nama,Produk\nA;B,C\n'), ';')
  assert.equal(detectDelimiter('SKU,Nama\tProduk\nA,B\tC\n'), '\t')
  assert.equal(detectDelimiter('tanpa pemisah\nsama sekali\n'), ',')
})

test('parseCsv: kolom berkutip dengan pemisah, kutip, dan baris baru', () => {
  const rows = parseCsv('SKU,Nama Produk\nBRD-0001,"Arduino, Mega ""R3"""\nBRD-0002,"Dua\nbaris"\n')
  assert.equal(rows[1].cells[1], 'Arduino, Mega "R3"')
  assert.equal(rows[2].cells[1], 'Dua\nbaris')
})

test('parseCsv: baris kosong dilewati tetapi nomor baris dipertahankan; CRLF dan BOM', () => {
  const rows = parseCsv('\uFEFFSKU,Nama Produk\r\n\r\nA-1,Satu\r\n,\r\nA-2,Dua\r\n')
  assert.deepEqual(
    rows.map((r) => r.line),
    [1, 3, 5],
  )
  assert.equal(rows[0].cells[0], 'SKU', 'BOM tidak boleh menempel pada judul')
  assert.equal(rows[2].cells[1], 'Dua')
})

test('parseCsv: terlalu banyak baris ditolak; berkas kosong menghasilkan daftar kosong', () => {
  const csv = 'SKU,Nama Produk\n' + Array.from({ length: 30 }, (_, i) => `S-${i},P ${i}`).join('\n')
  assert.throws(() => parseCsv(csv, { maxRows: 10 }), ImportFileError)
  assert.deepEqual(parseCsv(''), [])
})

test('decodeCsvBytes: UTF-8, UTF-8 BOM, UTF-16, dan Windows-1252', () => {
  const enc = new TextEncoder()
  assert.equal(decodeCsvBytes(enc.encode('Kabel – Ä')), 'Kabel – Ä')
  assert.equal(decodeCsvBytes(new Uint8Array([0xef, 0xbb, 0xbf, ...enc.encode('SKU')])), 'SKU')
  assert.equal(decodeCsvBytes(new Uint8Array([0xe9])), 'é', 'Windows-1252')
  const utf16 = new Uint8Array([0xff, 0xfe, 0x53, 0x00, 0x4b, 0x00, 0x55, 0x00])
  assert.equal(decodeCsvBytes(utf16), 'SKU')
})

// ------------------------------------------------------------ judul kolom

test('detectColumns: urutan bebas, kolom tambahan, dan alias judul', () => {
  const rows = parseCsv('Harga;Nama Produk;Stok;SKU\n1000;X;5;A-1\n')
  assert.deepEqual(detectColumns(rows), { header: 1, sku: 3, name: 1 })

  for (const [a, b] of [
    ['sku', 'name'],
    ['Kode Barang', 'Nama Barang'],
    ['KODE', 'NAMA'],
    ['SKU', 'Nama Produk'],
    [' sku ', ' NAMA  PRODUK '],
  ]) {
    const found = detectColumns(parseCsv(`Laporan master barang\n\n${a};${b}\nA-1;X\n`))
    assert.deepEqual(found, { header: 3, sku: 0, name: 1 }, `${a} / ${b}`)
  }
})

test('detectColumns: pesan menyebut judul yang terbaca bila kolom tidak ada', () => {
  assert.throws(
    () => detectColumns(parseCsv('Barang;Harga\nA;1\n')),
    (e) =>
      e instanceof ImportFileError &&
      e.message.includes('"Barang"') &&
      e.message.includes('"Harga"') &&
      e.message.includes('"SKU" dan "Nama Produk"'),
  )
  assert.throws(() => detectColumns(parseCsv('SKU\nA-1\n')), ImportFileError)
  assert.throws(() => detectColumns([]), ImportFileError)
})

test('extractRecords: melewati judul dan baris kosong, mempertahankan nomor baris', () => {
  const rows = parseCsv(
    'Judul\nSKU;Nama Produk\n brd-0001 ; Arduino   Mega \n;;catatan\nBRD-0002;\n;Tanpa SKU\n',
  )
  const records = extractRecords(rows, detectColumns(rows))
  assert.deepEqual(records, [
    { line: 3, sku: 'BRD-0001', name: 'Arduino Mega' },
    { line: 5, sku: 'BRD-0002', name: '' },
    { line: 6, sku: '', name: 'Tanpa SKU' },
  ])
})

// --------------------------------------------------------------- analisis

test('analyze: baru, sama, dan berubah', () => {
  const db = existing({ 'BRD-0001': 'Arduino Mega', 'BRD-0002': 'Arduino Uno' })
  const r = analyzeSkuRows(
    [
      rec(2, 'BRD-0001', 'Arduino Mega'),
      rec(3, 'brd-0002', 'Arduino UNO R3'),
      rec(4, 'BRD-0003', 'Arduino Nano'),
    ],
    db,
  )
  assert.equal(r[0].status, 'same')
  assert.equal(r[0].selected, false)
  assert.equal(r[0].existing_id, 1)
  assert.equal(r[1].status, 'changed')
  assert.equal(r[1].selected, false, 'perubahan nama tidak dipilih otomatis')
  assert.equal(r[1].existing_name, 'Arduino Uno')
  assert.equal(r[1].name, 'Arduino UNO R3')
  assert.equal(r[2].status, 'new')
  assert.equal(r[2].selected, true)
  assert.equal(r[2].existing_id, null)
})

test('analyze: perbedaan huruf besar-kecil = berubah; selisih spasi saja = sama', () => {
  assert.equal(
    analyzeSkuRows(
      [rec(2, 'BRD-0003', 'ARDUINO NANO V3')],
      existing({ 'BRD-0003': 'Arduino Nano V3' }),
    )[0].status,
    'changed',
  )
  assert.equal(
    analyzeSkuRows(
      [rec(2, 'BRD-0003', 'Arduino Nano V3')],
      existing({ 'BRD-0003': 'Arduino  Nano\u00A0V3 ' }),
    )[0].status,
    'same',
  )
})

test('analyze: pelanggaran aturan SKU/nama (sama dengan form SKU)', () => {
  const r = analyzeSkuRows(
    [
      rec(2, '', 'Tanpa SKU'),
      rec(3, 'BRD-0001', ''),
      rec(4, 'BRD 0001', 'Spasi di tengah'),
      rec(5, '-BRD', 'Diawali strip'),
      rec(6, 'BRD#1', 'Simbol'),
      rec(7, 'A'.repeat(51), 'SKU kepanjangan'),
      rec(8, 'A'.repeat(50), 'SKU pas 50'),
      rec(9, 'OK-1', 'n'.repeat(301)),
      rec(10, 'OK-2', 'n'.repeat(300)),
      rec(11, 'A.B_C-D/E', 'Karakter yang boleh'),
    ],
    [],
  )
  assert.deepEqual(
    r.map((x) => x.status),
    [
      'problem',
      'problem',
      'problem',
      'problem',
      'problem',
      'problem',
      'new',
      'problem',
      'new',
      'new',
    ],
  )
  assert.equal(r[0].message, 'SKU kosong.')
  assert.equal(r[1].message, 'Nama produk kosong.')
  assert.match(r[2].message, /huruf, angka/)
  assert.match(r[5].message, /50 karakter/)
  assert.match(r[7].message, /300 karakter/)
  assert.ok(r.filter((x) => x.status === 'problem').every((x) => x.selected === false))
})

test('analyze: duplikat persis diproses sekali; nama berbeda = semua bermasalah', () => {
  const same = analyzeSkuRows(
    [
      rec(2, 'BRD-0001', 'Arduino Mega'),
      rec(3, 'BRD-0002', 'Arduino Uno'),
      rec(4, 'brd-0001', 'Arduino Mega'),
    ],
    [],
  )
  assert.equal(same[0].status, 'new')
  assert.equal(same[2].status, 'same')
  assert.equal(same[2].selected, false)
  assert.match(same[2].message, /baris 2/)

  const conflict = analyzeSkuRows(
    [
      rec(2, 'BRD-0001', 'Arduino Mega'),
      rec(3, 'BRD-0002', 'Arduino Uno'),
      rec(9, 'BRD-0001', 'Arduino Mega R3'),
    ],
    [],
  )
  assert.deepEqual(
    conflict.map((x) => x.status),
    ['problem', 'new', 'problem'],
  )
  assert.match(conflict[0].message, /baris 2, 9/)
  assert.match(conflict[2].message, /nama berbeda/)
})

test('analyze: peringatan SKU mirip dan nama sama hanya untuk baris baru', () => {
  const db = existing({ 'BRD-0001': 'Arduino Mega', 'ESP-0012': 'ESP32 DevKit' })
  const r = analyzeSkuRows(
    [
      rec(2, 'BRD-001', 'Papan baru'),
      rec(3, 'XYZ-9', 'esp32  devkit'),
      rec(4, 'NEW-1', 'Berdiri sendiri'),
      rec(5, 'NEW-01', 'Dua mirip'),
      rec(6, 'BRD-0001', 'Arduino Mega'),
      rec(7, 'LONE-1', 'Tidak ada yang mirip'),
    ],
    db,
  )
  assert.equal(r[0].warning, 'Mirip dengan SKU BRD-0001')
  assert.equal(r[1].warning, 'Nama sama dengan SKU ESP-0012')
  assert.equal(r[2].warning, 'Mirip dengan SKU NEW-01')
  assert.equal(r[3].warning, 'Mirip dengan SKU NEW-1')
  assert.equal(r[4].warning, null)
  assert.equal(r[5].warning, null)
})

test('analyze: tidak mirip dengan dirinya sendiri; SKU berupa angka; nilai dipotong sesuai kolom', () => {
  const same = analyzeSkuRows([rec(2, '12345', 'Angka murni')], existing({ 12345: 'Angka murni' }))
  assert.equal(same[0].status, 'same')
  assert.equal(same[0].warning, null)

  const fresh = analyzeSkuRows([rec(2, '777', 'Baru')], existing({ 12345: 'Angka murni' }))
  assert.equal(fresh[0].status, 'new')
  assert.equal(fresh[0].warning, null)

  const long = analyzeSkuRows([rec(2, 'A'.repeat(400), 'n'.repeat(900))], [])
  assert.equal(long[0].status, 'problem')
  assert.equal(long[0].sku.length, 255)
  assert.equal(long[0].name.length, 500)
})

test('analyze: contoh nyata dari berkas master', () => {
  const db = existing({
    'BRD-0001':
      'Arduino Mega 2560 R3 ATmega 16U2 Compatible Board + Kabel USB – Pengembangan Proyek Elektronik',
  })
  const r = analyzeSkuRows(
    [
      rec(
        2,
        'BRD-0001',
        'Arduino Mega 2560 R3 ATmega 16U2 Compatible Board + Kabel USB – Pengembangan Proyek Elektronik',
      ),
      rec(3, 'BRD-0002', 'Arduino UNO R3 ATMEGA328P ATMEGA 16U2 Compatible Board + Kabel USB'),
      rec(4, 'BRD-0003', 'ARDUINO NANO V3 ATMEGA328P CH340C 5V BOARD'),
    ],
    db,
  )
  assert.deepEqual(
    r.map((x) => x.status),
    ['same', 'new', 'new'],
  )
  assert.deepEqual(
    r.map((x) => x.warning),
    [null, null, null],
  )
})

// ---------------------------------------------------------------- tampilan

test('statusTabs: urutan, label, dan jumlah', () => {
  const tabs = statusTabs({ total_rows: 10, counts: { new: 6, same: 2, changed: 1, problem: 1 } })
  assert.deepEqual(
    tabs.map((t) => [t.key, t.label, t.count]),
    [
      ['', 'Semua', 10],
      ['new', 'Baru', 6],
      ['changed', 'Berubah', 1],
      ['same', 'Sama', 2],
      ['problem', 'Bermasalah', 1],
    ],
  )
  assert.equal(statusTabs(null)[0].count, 0)
})

test('pageWindow dan formatCount', () => {
  assert.deepEqual(pageWindow(1, 1), [1])
  assert.deepEqual(pageWindow(1, 0), [])
  assert.deepEqual(pageWindow(2, 3), [1, 2, 3])
  assert.deepEqual(pageWindow(1, 52), [1, 2, '…', 52])
  assert.deepEqual(pageWindow(26, 52), [1, '…', 25, 26, 27, '…', 52])
  assert.deepEqual(pageWindow(52, 52), [1, '…', 51, 52])
  assert.equal(formatCount(2569), '2.569')
  assert.equal(formatCount(undefined), '0')
})

test('isSelectable: hanya baris baru dan berubah', () => {
  assert.deepEqual(
    ['new', 'changed', 'same', 'problem'].map((status) => isSelectable({ status })),
    [true, true, false, false],
  )
  assert.equal(isSelectable(null), false)
})

test('validateImportFile: format, kosong, dan ukuran', () => {
  const f = (name, size) => ({ name, size })
  assert.equal(validateImportFile(f('master.xlsx', 100)), '')
  assert.equal(validateImportFile(f('MASTER.CSV', 100)), '')
  assert.match(validateImportFile(null), /Pilih berkas/)
  assert.match(validateImportFile(f('daftar.pdf', 100)), /\.xlsx atau \.csv/)
  assert.match(validateImportFile(f('daftar', 100)), /\.xlsx atau \.csv/)
  assert.match(validateImportFile(f('master.xlsx', 0)), /kosong/)
  assert.match(validateImportFile(f('master.xlsx', MAX_FILE_BYTES + 1)), /maksimal 5 MB/)
  assert.equal(validateImportFile(f('master.xlsx', MAX_FILE_BYTES)), '')
})

test('templat CSV bisa dibaca kembali oleh pembaca kita', () => {
  const rows = parseCsv(buildTemplateCsv())
  assert.deepEqual(detectColumns(rows), { header: 1, sku: 0, name: 1 })
  const records = extractRecords(rows, detectColumns(rows))
  assert.equal(records.length, 2)
  assert.equal(
    analyzeSkuRows(records, []).every((r) => r.status === 'new'),
    true,
  )
})

test('pilihan baris per halaman: 10, 25, 50, 100, 200; bawaan 50', () => {
  assert.deepEqual(PER_PAGE_OPTIONS, [10, 25, 50, 100, 200])
  assert.ok(PER_PAGE_OPTIONS.includes(DEFAULT_PER_PAGE))
  assert.equal(DEFAULT_PER_PAGE, 50)
})
