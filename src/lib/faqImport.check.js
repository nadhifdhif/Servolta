import assert from 'node:assert/strict'
import { test } from 'node:test'
import {
  analyzeFaqRows,
  answerKey,
  buildFaqTemplateCsv,
  cleanAnswer,
  cleanQuestion,
  defaultSelection,
  detectFaqColumns,
  extractFaqRecords,
  filterRows,
  paginateRows,
  planFaqImport,
  questionKey,
  selectionPayload,
  summarizeRows,
  truncateText,
} from './faqImport.js'
import { ImportFileError, cleanSku, parseCsv } from './skuImport.js'

// Kasus-kasus di bawah SAMA dengan tes backend (FaqImportAnalyzerTest): aturan kedua sisi harus seragam.

const NBSP = String.fromCharCode(0xa0)
const ZW = String.fromCharCode(0x200b)

const rec = (line, sku, question, answer) => ({
  line,
  sku: cleanSku(sku),
  question: cleanQuestion(question),
  answer: cleanAnswer(answer),
})
const products = (skus = ['BRD-0001', 'BRD-0002']) =>
  skus.map((sku, i) => ({ id: i + 1, sku, name: `Produk ${sku}` }))
const faqs = (productId, pairs) =>
  pairs.map(([question, answer], i) => ({
    id: productId * 100 + i + 1,
    product_id: productId,
    question,
    answer,
  }))
const statuses = (rows) => rows.map((r) => r.status)

// ------------------------------------------------------------ pembersihan

test('cleanAnswer: baris baru dipertahankan tetapi dirapikan', () => {
  const raw = `  Langkah 1  \r\nLangkah 2${NBSP}\r\n\r\n\r\n\r\nLangkah 3${ZW}   \n`
  assert.equal(cleanAnswer(raw), 'Langkah 1\nLangkah 2\n\nLangkah 3')
  assert.equal(cleanAnswer(` \n${NBSP} \n`), '')
  assert.equal(cleanAnswer('a\rb'), 'a\nb')
  assert.equal(cleanAnswer(null), '')
})

test('cleanQuestion: satu baris', () => {
  assert.equal(cleanQuestion(`  Apakah \n ready${NBSP}stok?  `), 'Apakah ready stok?')
})

test('questionKey: huruf besar-kecil, spasi, dan tanda baca diabaikan', () => {
  for (const q of [
    'Berapa garansinya?',
    'berapa  garansinya ?',
    'BERAPA GARANSINYA',
    'Berapa, garansinya!',
  ]) {
    assert.equal(questionKey(q), 'berapagaransinya', q)
  }
  assert.notEqual(questionKey('Berapa garansinya?'), questionKey('Berapa harganya?'))
  assert.equal(questionKey('?!...'), '')
  assert.equal(questionKey('Apakah 12V bisa?'), 'apakah12vbisa')
})

test('answerKey: selisih spasi diabaikan, huruf besar-kecil dibedakan', () => {
  assert.equal(answerKey('Satu  dua\n\ntiga '), answerKey('Satu dua tiga'))
  assert.notEqual(answerKey('Satu dua'), answerKey('SATU dua'))
})

// ------------------------------------------------------------ judul kolom

test('detectFaqColumns: urutan bebas, judul di bawah baris judul laporan, dan kolom yang diabaikan', () => {
  const rows = parseCsv(
    'Laporan FAQ\n\nSKU;NAME;QUESTION;ANSWER;CROSS;UP;SUGGEST NAME\nA-1;x;Q?;A.;B-1;;y\n',
  )
  const columns = detectFaqColumns(rows)
  assert.equal(columns.header, 3)
  assert.deepEqual([columns.sku, columns.question, columns.answer], [0, 2, 3])
  assert.deepEqual(columns.ignored, ['NAME', 'CROSS', 'UP', 'SUGGEST NAME'])
})

test('detectFaqColumns: judul berbahasa Indonesia', () => {
  const columns = detectFaqColumns(parseCsv('Jawaban;Kode Barang; Pertanyaan \n'))
  assert.deepEqual([columns.sku, columns.question, columns.answer], [1, 2, 0])
  assert.deepEqual(columns.ignored, [])
})

test('detectFaqColumns: pesan menyebut kolom yang hilang dan judul yang terbaca', () => {
  assert.throws(
    () => detectFaqColumns(parseCsv('SKU;NAME;QUESTION\nA;B;C\n')),
    (e) =>
      e instanceof ImportFileError &&
      e.message.includes('"Jawaban" (ANSWER) tidak ditemukan') &&
      !e.message.includes('"SKU" tidak') &&
      e.message.includes('"QUESTION"'),
  )
  assert.throws(
    () => detectFaqColumns(parseCsv('Barang;Harga\n')),
    (e) => e.message.includes('"SKU", "Pertanyaan" (QUESTION), "Jawaban" (ANSWER) tidak ditemukan'),
  )
  assert.throws(() => detectFaqColumns([]), ImportFileError)
})

test('extractFaqRecords: melewati judul dan baris yang kosong seluruhnya', () => {
  const rows = parseCsv(
    'SKU;QUESTION;ANSWER\n brd-0001 ; Apakah  ready? ;Ready kak.  \n;;;catatan\nBRD-0001;;\n;;Jawaban tanpa pertanyaan\n',
  )
  assert.deepEqual(extractFaqRecords(rows, detectFaqColumns(rows)), [
    { line: 2, sku: 'BRD-0001', question: 'Apakah ready?', answer: 'Ready kak.' },
    { line: 4, sku: 'BRD-0001', question: '', answer: '' },
    { line: 5, sku: '', question: '', answer: 'Jawaban tanpa pertanyaan' },
  ])
})

// --------------------------------------------------------------- analisis

test('analyze: baru, sama, dan berubah', () => {
  const stored = faqs(1, [
    ['Berapa garansinya?', '1 tahun.'],
    ['Apakah ready?', 'Ready kak.'],
  ])
  const r = analyzeFaqRows(
    [
      rec(2, 'BRD-0001', 'berapa  garansinya ?', '1  tahun.'),
      rec(3, 'BRD-0001', 'Apakah ready?', 'Ready, stok banyak.'),
      rec(4, 'BRD-0001', 'Apakah bisa COD?', 'Bisa kak.'),
    ],
    products(),
    stored,
  )
  assert.equal(r[0].status, 'same')
  assert.equal(r[0].selected, false)
  assert.equal(r[0].existing_id, 101)
  assert.equal(r[1].status, 'changed')
  assert.equal(r[1].selected, false, 'perubahan jawaban tidak dipilih otomatis')
  assert.equal(r[1].existing_id, 102)
  assert.equal(r[1].existing_answer, 'Ready kak.')
  assert.equal(r[1].answer, 'Ready, stok banyak.')
  assert.equal(r[2].status, 'new')
  assert.equal(r[2].selected, true)
  assert.equal(r[2].existing_id, null)
  assert.equal(r[2].product_name, 'Produk BRD-0001')
})

test('analyze: pertanyaan yang sama untuk produk lain adalah baru', () => {
  const r = analyzeFaqRows(
    [rec(2, 'BRD-0002', 'Apakah ready?', 'Ready.')],
    products(),
    faqs(1, [['Apakah ready?', 'Ready.']]),
  )
  assert.equal(r[0].status, 'new')
})

test('analyze: selisih spasi pada jawaban = sama, selisih huruf besar = berubah', () => {
  const r = analyzeFaqRows(
    [
      rec(2, 'BRD-0001', 'Q satu?', 'Langkah 1   Langkah 2'),
      rec(3, 'BRD-0001', 'Q dua?', 'READY kak'),
    ],
    products(),
    faqs(1, [
      ['Q satu?', 'Langkah 1\nLangkah 2'],
      ['Q dua?', 'Ready kak'],
    ]),
  )
  assert.deepEqual(statuses(r), ['same', 'changed'])
})

test('analyze: masalah pada baris', () => {
  const r = analyzeFaqRows(
    [
      rec(2, '', 'Q?', 'A.'),
      rec(3, 'BRD-0001', '', 'A.'),
      rec(4, 'BRD-0001', 'Q?', ''),
      rec(5, 'XXX-9', 'Q?', 'A.'),
      rec(6, 'BRD-0001', 'q'.repeat(501), 'A.'),
      rec(7, 'BRD-0001', 'q'.repeat(500), 'A.'),
      rec(8, 'BRD-0001', 'Q8?', 'a'.repeat(5001)),
      rec(9, 'BRD-0001', 'Q9?', 'a'.repeat(5000)),
      rec(10, 'BRD-0001', '?!...', 'A.'),
    ],
    products(),
    [],
  )
  assert.deepEqual(statuses(r), [
    'problem',
    'problem',
    'problem',
    'problem',
    'problem',
    'new',
    'problem',
    'new',
    'problem',
  ])
  assert.equal(r[0].message, 'SKU kosong.')
  assert.equal(r[1].message, 'Pertanyaan kosong.')
  assert.equal(r[2].message, 'Jawaban kosong.')
  assert.equal(r[3].message, 'SKU tidak terdaftar. Tambahkan produknya dulu lewat Impor SKU.')
  assert.equal(r[4].message, 'Pertanyaan lebih dari 500 karakter.')
  assert.equal(r[6].message, 'Jawaban lebih dari 5.000 karakter.')
  assert.equal(r[8].message, 'Pertanyaan tidak berisi huruf atau angka.')
  assert.ok(r.filter((x) => x.status === 'problem').every((x) => x.selected === false))
})

test('analyze: duplikat persis diproses sekali; konflik memblokir semua kemunculan', () => {
  const dup = analyzeFaqRows(
    [rec(2, 'BRD-0001', 'Apakah ready?', 'Ready.'), rec(3, 'BRD-0001', 'apakah ready', 'Ready.')],
    products(),
    [],
  )
  assert.deepEqual(statuses(dup), ['new', 'same'])
  assert.match(dup[1].message, /baris 2/)
  assert.equal(dup[0].warning, null, 'duplikat persis bukan salah salin')
  assert.equal(dup[1].warning, null)

  const conflict = analyzeFaqRows(
    [
      rec(2, 'BRD-0001', 'Apakah sudah termasuk kabel?', 'Jawaban satu.'),
      rec(3, 'BRD-0001', 'Lain?', 'Jawaban lain.'),
      rec(5, 'BRD-0001', 'Apakah sudah termasuk kabel?', 'Jawaban dua.'),
    ],
    products(),
    [],
  )
  assert.deepEqual(statuses(conflict), ['problem', 'new', 'problem'])
  assert.match(conflict[0].message, /baris 2, 5 dengan jawaban berbeda/)

  const other = analyzeFaqRows(
    [rec(2, 'BRD-0001', 'Apakah ready?', 'Ready.'), rec(3, 'BRD-0002', 'Apakah ready?', 'Habis.')],
    products(),
    [],
  )
  assert.deepEqual(statuses(other), ['new', 'new'])
})

test('analyze: jawaban sama untuk pertanyaan berbeda memberi peringatan', () => {
  const r = analyzeFaqRows(
    [
      rec(2, 'BRD-0001', 'Kenapa port tidak terdeteksi?', 'Cek kabel dan driver.'),
      rec(3, 'BRD-0001', 'Apakah bisa untuk HID?', 'Cek kabel  dan driver.'),
      rec(4, 'BRD-0001', 'Pertanyaan baru?', 'Jawaban yang sudah ada.'),
      rec(5, 'BRD-0001', 'Sendirian?', 'Jawaban unik.'),
      rec(6, 'BRD-0002', 'Kenapa port tidak terdeteksi?', 'Cek kabel dan driver.'),
    ],
    products(),
    faqs(1, [['Pertanyaan lama?', 'Jawaban yang sudah ada.']]),
  )
  assert.equal(r[0].warning, 'Jawaban sama persis dengan baris 3 (pertanyaan berbeda)')
  assert.equal(r[1].warning, 'Jawaban sama persis dengan baris 2 (pertanyaan berbeda)')
  assert.equal(r[2].warning, 'Jawaban sama persis dengan FAQ lain milik produk ini')
  assert.equal(r[3].warning, null)
  assert.equal(r[4].warning, null, 'produk lain tidak dihitung')
  assert.deepEqual(statuses(r), ['new', 'new', 'new', 'new', 'new'])
})

test('analyze: beberapa FAQ tersimpan dengan pertanyaan setara', () => {
  const stored = faqs(1, [
    ['Garansi?', 'Satu tahun.'],
    ['garansi', 'Dua tahun.'],
  ])
  assert.equal(
    analyzeFaqRows([rec(2, 'BRD-0001', 'Garansi?', 'Dua tahun.')], products(), stored)[0].status,
    'same',
  )
  const changed = analyzeFaqRows(
    [rec(2, 'BRD-0001', 'Garansi?', 'Tiga tahun.')],
    products(),
    stored,
  )[0]
  assert.equal(changed.status, 'changed')
  assert.equal(changed.existing_id, 101, 'yang pertama (id terkecil) diperbarui')
})

test('analyze: teks keluaran dibatasi untuk nilai yang terlalu panjang', () => {
  const r = analyzeFaqRows([rec(2, 'BRD-0001', 'Q?', 'a'.repeat(20000))], products(), [])
  assert.equal(r[0].status, 'problem')
  assert.equal([...r[0].answer].length, 5001)
})

test('analyze: contoh nyata dari berkas FAQ', () => {
  const r = analyzeFaqRows(
    [
      rec(
        2,
        'BRD-0001',
        'Apakah perlu menginstal driver terlebih dahulu?',
        'Biasanya tidak perlu kak.',
      ),
      rec(
        3,
        'BRD-0001',
        'Apakah sudah termasuk kabel?',
        'Perbedaan untuk produk tersebut yaitu IC serial.',
      ),
      rec(4, 'BRD-0001', 'Apakah produk ini original?', 'IC yang dipakai adalah IC Original.'),
      rec(5, 'BRD-0001', 'Apakah sudah termasuk kabel?', 'Sudah include dengan kabel datanya.'),
      rec(
        6,
        'BRD-0001',
        'Kenapa port tidak terdeteksi?',
        'Kita bantu troubleshoot.\nLangkah Pertama>> driver.',
      ),
      rec(
        7,
        'BRD-0001',
        'Apakah bisa digunakan untuk HID?',
        'Kita bantu troubleshoot.\nLangkah Pertama>> driver.',
      ),
    ],
    products(),
    [],
  )
  assert.deepEqual(statuses(r), ['new', 'problem', 'new', 'problem', 'new', 'new'])
  assert.match(r[1].message, /baris 3, 5/)
  assert.match(r[4].warning, /baris 7/)
  assert.match(r[5].warning, /baris 6/)
  assert.equal(r[0].warning, null)
})

// ---------------------------------------------------------------- rencana

test('plan: hanya baris yang statusnya masih sama dengan yang dilihat pengguna yang ditulis', () => {
  const records = [
    rec(2, 'BRD-0001', 'Apakah ready?', 'Ready, stok banyak.'),
    rec(3, 'BRD-0001', 'Apakah bisa COD?', 'Bisa kak.'),
    rec(4, 'BRD-0002', 'Apakah bisa COD?', 'Bisa.'),
  ]
  const prods = products()

  const atPreview = analyzeFaqRows(records, prods, faqs(1, [['Apakah ready?', 'Ready kak.']]))
  assert.deepEqual(statuses(atPreview), ['changed', 'new', 'new'])

  const same = planFaqImport(atPreview, [3, 4], [2], prods)
  assert.equal(same.skipped, 0)
  assert.deepEqual(same.inserts, [
    { product_id: 1, question: 'Apakah bisa COD?', answer: 'Bisa kak.' },
    { product_id: 2, question: 'Apakah bisa COD?', answer: 'Bisa.' },
  ])
  assert.deepEqual(same.updates, [
    { id: 101, question: 'Apakah ready?', answer: 'Ready, stok banyak.' },
  ])

  // Sejak pratinjau: orang lain membuat FAQ COD (jawaban lain) dan memperbarui "ready".
  const later = faqs(1, [
    ['Apakah ready?', 'Ready, stok banyak.'],
    ['Apakah bisa COD?', 'Jawaban orang lain.'],
  ])
  const stale = planFaqImport(analyzeFaqRows(records, prods, later), [3, 4], [2], prods)
  assert.equal(stale.skipped, 2, 'baris 2 kini "sama", baris 3 kini "berubah"')
  assert.deepEqual(stale.inserts, [
    { product_id: 2, question: 'Apakah bisa COD?', answer: 'Bisa.' },
  ])
  assert.deepEqual(stale.updates, [])
})

test('plan: baris tak dikenal, sama, bermasalah, dan duplikat diabaikan', () => {
  const records = [
    rec(2, 'BRD-0001', 'Q satu?', 'A1.'),
    rec(3, 'XXX-9', 'Q?', 'A.'),
    rec(4, 'BRD-0001', 'Q satu', 'A1.'),
  ]
  const prods = products()
  const rows = analyzeFaqRows(records, prods, [])
  const plan = planFaqImport(rows, [2, 2, 3, 4, 999], [2, 3], prods)
  assert.equal(plan.inserts.length, 1)
  assert.deepEqual(plan.updates, [])
  assert.equal(plan.skipped, 5)
})

// ---------------------------------------------------------------- tampilan

const sample = () => [
  {
    line: 2,
    sku: 'A-1',
    product_name: 'Arduino Mega',
    question: 'Garansi?',
    answer: 'Satu tahun.',
    status: 'new',
    warning: null,
  },
  {
    line: 3,
    sku: 'A-1',
    product_name: 'Arduino Mega',
    question: 'Ready?',
    answer: 'Ready kak.',
    status: 'changed',
    warning: 'Mirip',
  },
  {
    line: 4,
    sku: 'B-2',
    product_name: 'ESP32',
    question: 'COD?',
    answer: 'Bisa.',
    status: 'same',
    warning: null,
  },
  {
    line: 5,
    sku: 'XXX',
    product_name: null,
    question: 'Q?',
    answer: 'A.',
    status: 'problem',
    warning: null,
  },
  {
    line: 6,
    sku: 'B-2',
    product_name: 'ESP32',
    question: 'Kabel?',
    answer: 'Sudah.',
    status: 'new',
    warning: null,
  },
]

test('summarizeRows, defaultSelection, dan selectionPayload', () => {
  const rows = sample()
  assert.deepEqual(summarizeRows(rows), {
    counts: { new: 2, same: 1, changed: 1, problem: 1 },
    warnings: 1,
  })
  assert.deepEqual([...defaultSelection(rows)].sort(), [2, 6])

  const picked = new Set([6, 3, 2, 4, 5, 99]) // 4 sama, 5 bermasalah, 99 tidak ada
  assert.deepEqual(selectionPayload(rows, picked), { new: [2, 6], changed: [3] })
  assert.deepEqual(selectionPayload(rows, new Set()), { new: [], changed: [] })
})

test('filterRows: status, kata kunci pada SKU/produk/pertanyaan/jawaban, dan peringatan', () => {
  const rows = sample()
  assert.equal(filterRows(rows).length, 5)
  assert.deepEqual(
    filterRows(rows, { status: 'new' }).map((r) => r.line),
    [2, 6],
  )
  assert.deepEqual(
    filterRows(rows, { query: 'esp32' }).map((r) => r.line),
    [4, 6],
  )
  assert.deepEqual(
    filterRows(rows, { query: '  KABEL ' }).map((r) => r.line),
    [6],
  )
  assert.deepEqual(
    filterRows(rows, { query: 'ready kak' }).map((r) => r.line),
    [3],
  )
  assert.deepEqual(
    filterRows(rows, { warningOnly: true }).map((r) => r.line),
    [3],
  )
  assert.deepEqual(
    filterRows(rows, { status: 'new', query: 'esp32' }).map((r) => r.line),
    [6],
  )
  assert.equal(filterRows(rows, { query: 'tidak ada' }).length, 0)
})

test('paginateRows: halaman, batas, dan halaman di luar rentang', () => {
  const list = Array.from({ length: 25 }, (_, i) => i + 1)
  assert.deepEqual(paginateRows(list, 1, 10), {
    data: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10],
    meta: { page: 1, lastPage: 3, total: 25 },
  })
  assert.equal(paginateRows(list, 3, 10).data.length, 5)
  assert.equal(paginateRows(list, 99, 10).meta.page, 3, 'dibatasi ke halaman terakhir')
  assert.equal(paginateRows(list, -5, 10).meta.page, 1)
  assert.deepEqual(paginateRows([], 1, 10), { data: [], meta: { page: 1, lastPage: 1, total: 0 } })
  assert.equal(paginateRows(list, 1, 200).meta.lastPage, 1)
})

test('truncateText dan templat CSV', () => {
  assert.deepEqual(truncateText('pendek', 10), { text: 'pendek', truncated: false })
  const long = truncateText('a'.repeat(300), 200)
  assert.equal(long.truncated, true)
  assert.equal([...long.text].length, 201)
  assert.deepEqual(truncateText(null), { text: '', truncated: false })

  const rows = parseCsv(buildFaqTemplateCsv())
  const columns = detectFaqColumns(rows)
  assert.deepEqual([columns.header, columns.sku, columns.question, columns.answer], [1, 0, 1, 2])
  const records = extractFaqRecords(rows, columns)
  assert.equal(records.length, 1)
  assert.match(records[0].answer, /termasuk kabel USB/)
})
