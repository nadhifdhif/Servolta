// Logika murni impor FAQ dari Excel/CSV di sisi frontend.
//
// Dua kegunaan:
//   1. Pembantu tampilan: pratinjau ditangani SEPENUHNYA di browser (saring, cari, halaman, centang).
//   2. Cermin dari backend (app/Support/FaqImportAnalyzer.php) yang dipakai MODE CONTOH untuk membaca CSV
//      dan menentukan status baris. Di mode sungguhan, analisis dikerjakan server; aturan keduanya harus
//      tetap sama (tes memakai kasus yang sama di sisi masing-masing).
//
// Impor FAQ tidak menyimpan apa pun di server sebelum Simpan: berkasnya dikirim dua kali (pratinjau, lalu
// simpan bersama nomor baris yang dicentang) dan server menganalisis ulang terhadap database saat itu.

import { ImportFileError, cleanSku, cleanText, isSelectable } from './skuImport.js'

export const QUESTION_MAX = 500
export const ANSWER_MAX = 5000

// ------------------------------------------------------------ pembersihan

export const cleanQuestion = cleanText

// Jawaban boleh berbaris-baris: akhir baris dirapikan, baris kosong berturut-turut dibatasi satu,
// karakter lebar-nol dibuang, NBSP menjadi spasi.
export function cleanAnswer(value) {
  return String(value ?? '')
    .replace(/[\u200B-\u200D\u2060\uFEFF]/g, '')
    .replace(/[\u00A0]/g, ' ')
    .replace(/[\u2028\u2029]/g, '\n')
    .replace(/\r\n?/g, '\n')
    .split('\n')
    .map((line) => line.replace(/\s+$/, ''))
    .join('\n')
    .trim()
    .replace(/\n{3,}/g, '\n\n')
}

// Huruf kecil, hanya huruf dan angka ("Garansi nya?" dan "garansi  nya ?" sama).
export const questionKey = (question) =>
  String(question ?? '')
    .toLowerCase()
    .replace(/[^\p{L}\p{N}]+/gu, '')

// Selisih spasi dan baris baru diabaikan; huruf besar-kecil dibedakan.
export const answerKey = (answer) =>
  String(answer ?? '')
    .trim()
    .replace(/\s+/g, ' ')

// ------------------------------------------------------------ judul kolom

const SKU_HEADERS = ['sku', 'kode', 'kodesku', 'kodebarang', 'kodeproduk', 'kodeitem']
const QUESTION_HEADERS = ['question', 'pertanyaan', 'tanya']
const ANSWER_HEADERS = ['answer', 'jawaban', 'jawab']
const HEADER_SEARCH_ROWS = 20

const headerKey = (text) =>
  cleanText(text)
    .toLowerCase()
    .replace(/[^a-z0-9]/g, '')
const clip = (text, width) => (text.length > width ? text.slice(0, width - 1) + '…' : text)

// Mencari baris judul dan kolom SKU, pertanyaan, dan jawaban. Kolom lain dilaporkan sebagai `ignored`.
// Mengembalikan { header, sku, question, answer, ignored } (kolom mulai 0).
export function detectFaqColumns(rows) {
  let best = null

  for (const { line, cells } of rows.slice(0, HEADER_SEARCH_ROWS)) {
    const found = { sku: null, question: null, answer: null }
    cells.forEach((text, col) => {
      const key = headerKey(text)
      if (found.sku === null && SKU_HEADERS.includes(key)) found.sku = col
      else if (found.question === null && QUESTION_HEADERS.includes(key)) found.question = col
      else if (found.answer === null && ANSWER_HEADERS.includes(key)) found.answer = col
    })

    const hits = Object.values(found).filter((c) => c !== null).length
    if (hits === 3) {
      const used = [found.sku, found.question, found.answer]
      const ignored = []
      cells.forEach((text, col) => {
        const clean = cleanText(text)
        if (clean !== '' && !used.includes(col)) ignored.push(clip(clean, 40))
      })
      return { header: line, ...found, ignored }
    }
    if (best === null || hits > best.hits) best = { hits, found }
  }

  const missing = []
  const labels = {
    sku: '"SKU"',
    question: '"Pertanyaan" (QUESTION)',
    answer: '"Jawaban" (ANSWER)',
  }
  for (const [key, label] of Object.entries(labels)) {
    if (best === null || best.found[key] === null) missing.push(label)
  }
  const first = (rows[0]?.cells ?? []).map(cleanText).filter((h) => h !== '')
  const seen = first.length
    ? ` Judul yang terbaca di baris pertama: ${first
        .slice(0, 7)
        .map((h) => `"${clip(h, 30)}"`)
        .join(', ')}.`
    : ''
  throw new ImportFileError(
    `Kolom ${missing.join(', ')} tidak ditemukan.${seen} Judul yang dibutuhkan: SKU, QUESTION, dan ANSWER.`,
  )
}

// Baris data di bawah judul; baris yang SKU, pertanyaan, dan jawabannya kosong semua dilewati.
export function extractFaqRecords(rows, columns) {
  const records = []
  for (const { line, cells } of rows) {
    if (line <= columns.header) continue
    const sku = cleanSku(cells[columns.sku] ?? '')
    const question = cleanQuestion(cells[columns.question] ?? '')
    const answer = cleanAnswer(cells[columns.answer] ?? '')
    if (sku === '' && question === '' && answer === '') continue
    records.push({ line, sku, question, answer })
  }
  return records
}

// ----------------------------------------------------------------- analisis

function fieldProblem(record, productsBySku) {
  if (record.sku === '') return 'SKU kosong.'
  if (record.question === '') return 'Pertanyaan kosong.'
  if (record.answer === '') return 'Jawaban kosong.'
  if (!productsBySku.has(record.sku)) {
    return 'SKU tidak terdaftar. Tambahkan produknya dulu lewat Impor SKU.'
  }
  if ([...record.question].length > QUESTION_MAX) {
    return `Pertanyaan lebih dari ${QUESTION_MAX} karakter.`
  }
  if ([...record.answer].length > ANSWER_MAX) return 'Jawaban lebih dari 5.000 karakter.'
  return null
}

const cap = (text, max) => [...text].slice(0, max).join('')

function warningFor(i, sku, productId, checked, records, byAnswer, stored) {
  const notes = []
  const { akey, qkey } = checked[i]

  const otherLines = (byAnswer.get(`${sku}|${akey}`) ?? [])
    .filter((j) => j !== i && checked[j].qkey !== qkey)
    .map((j) => records[j].line)
  if (otherLines.length) {
    notes.push(
      `Jawaban sama persis dengan baris ${otherLines.slice(0, 3).join(', ')} (pertanyaan berbeda)`,
    )
  }

  const sameAnswer = stored.get(productId)?.a.get(akey) ?? []
  if (sameAnswer.some((faq) => questionKey(faq.question) !== qkey)) {
    notes.push('Jawaban sama persis dengan FAQ lain milik produk ini')
  }

  if (!notes.length) return null
  const joined = notes.join('; ')
  return [...joined].length > 250 ? [...joined].slice(0, 249).join('') + '…' : joined
}

const push = (map, key, value) => {
  if (!map.has(key)) map.set(key, [])
  map.get(key).push(value)
}

// Status tiap baris. `products`: [{ id, sku, name }]; `faqs`: [{ id, product_id, question, answer }].
// Mengembalikan [{ line, sku, product_name, question, answer, status, selected, existing_id,
// existing_answer, message, warning }].
export function analyzeFaqRows(records, products, faqs) {
  const productsBySku = new Map(products.map((p) => [cleanSku(p.sku), p]))

  // 1) Pemeriksaan bentuk + kunci.
  const checked = records.map((record) => {
    let problem = fieldProblem(record, productsBySku)
    const qkey = problem === null ? questionKey(record.question) : ''
    if (problem === null && qkey === '') problem = 'Pertanyaan tidak berisi huruf atau angka.'
    return { problem, qkey, akey: answerKey(record.answer) }
  })

  // 2) Kemunculan (SKU + pertanyaan) dan (SKU + jawaban) di berkas, hanya dari baris yang sah.
  const byQuestion = new Map()
  const byAnswer = new Map()
  records.forEach((record, i) => {
    if (checked[i].problem !== null) return
    push(byQuestion, `${record.sku}|${checked[i].qkey}`, i)
    push(byAnswer, `${record.sku}|${checked[i].akey}`, i)
  })

  // 3) FAQ tersimpan, diindeks per produk.
  const stored = new Map()
  for (const faq of faqs) {
    if (!stored.has(faq.product_id)) stored.set(faq.product_id, { q: new Map(), a: new Map() })
    const entry = stored.get(faq.product_id)
    push(entry.q, questionKey(faq.question), faq)
    push(entry.a, answerKey(faq.answer), faq)
  }
  for (const entry of stored.values()) {
    for (const list of entry.q.values()) list.sort((x, y) => x.id - y.id)
  }

  // 4) Status per baris.
  const firstOfGroup = new Map()
  return records.map((record, i) => {
    const { sku } = record
    const product = productsBySku.get(sku) ?? null
    const base = {
      line: record.line,
      sku: cap(sku, 255),
      product_name: product?.name ?? null,
      question: cap(record.question, QUESTION_MAX + 1),
      answer: cap(record.answer, ANSWER_MAX + 1),
      selected: false,
      existing_id: null,
      existing_answer: null,
      message: null,
      warning: null,
    }

    if (checked[i].problem !== null) {
      return { ...base, status: 'problem', message: checked[i].problem }
    }

    const groupKey = `${sku}|${checked[i].qkey}`
    const group = byQuestion.get(groupKey)
    if (group.length > 1) {
      if (new Set(group.map((j) => checked[j].akey)).size > 1) {
        const lines = group.map((j) => records[j].line)
        const shown = lines.slice(0, 5).join(', ') + (lines.length > 5 ? ', …' : '')
        return {
          ...base,
          status: 'problem',
          message: `Pertanyaan yang sama muncul di baris ${shown} dengan jawaban berbeda.`,
        }
      }
      if (firstOfGroup.has(groupKey)) {
        return {
          ...base,
          status: 'same',
          message: `Duplikat dalam berkas (sama dengan baris ${firstOfGroup.get(groupKey)}), dilewati.`,
        }
      }
      firstOfGroup.set(groupKey, record.line)
    }

    const sameQuestion = stored.get(product.id)?.q.get(checked[i].qkey) ?? []
    const warning = () => warningFor(i, sku, product.id, checked, records, byAnswer, stored)

    if (!sameQuestion.length) return { ...base, status: 'new', selected: true, warning: warning() }

    const identical = sameQuestion.find((faq) => answerKey(faq.answer) === checked[i].akey)
    if (identical) return { ...base, status: 'same', existing_id: identical.id }

    return {
      ...base,
      status: 'changed',
      existing_id: sameQuestion[0].id,
      existing_answer: cap(sameQuestion[0].answer, ANSWER_MAX + 1),
      message: 'Jawaban berbeda dari yang tersimpan.',
      warning: warning(),
    }
  })
}

// Rencana penulisan dari baris yang dipilih: hanya baris yang statusnya SAAT INI masih sama dengan yang
// dilihat pengguna ("baru" / "berubah"). Sisanya dilewati, jadi pekerjaan orang lain tidak ditimpa.
export function planFaqImport(rows, newLines, changedLines, products) {
  const byLine = new Map(rows.map((row) => [row.line, row]))
  const productsBySku = new Map(products.map((p) => [cleanSku(p.sku), p]))
  const inserts = []
  const updates = []
  let skipped = 0

  for (const line of new Set(newLines)) {
    const row = byLine.get(line)
    if (!row || row.status !== 'new') {
      skipped++
      continue
    }
    inserts.push({
      product_id: productsBySku.get(row.sku).id,
      question: row.question,
      answer: row.answer,
    })
  }
  for (const line of new Set(changedLines)) {
    const row = byLine.get(line)
    if (!row || row.status !== 'changed') {
      skipped++
      continue
    }
    updates.push({ id: row.existing_id, question: row.question, answer: row.answer })
  }
  return { inserts, updates, skipped }
}

// ------------------------------------------------------- pembantu tampilan

export function summarizeRows(rows) {
  const counts = { new: 0, same: 0, changed: 0, problem: 0 }
  let warnings = 0
  for (const row of rows) {
    counts[row.status]++
    if (row.warning) warnings++
  }
  return { counts, warnings }
}

const normalizeText = (text) => String(text ?? '').toLowerCase()

// Saringan pratinjau di browser: status, kata kunci (SKU, nama produk, pertanyaan, jawaban), peringatan.
export function filterRows(rows, { status = '', query = '', warningOnly = false } = {}) {
  const needle = normalizeText(query).trim()
  return rows.filter(
    (row) =>
      (!status || row.status === status) &&
      (!warningOnly || row.warning) &&
      (!needle ||
        normalizeText(row.sku).includes(needle) ||
        normalizeText(row.product_name).includes(needle) ||
        normalizeText(row.question).includes(needle) ||
        normalizeText(row.answer).includes(needle)),
  )
}

// Halaman ke-`page` (mulai 1) dari daftar; halaman di luar rentang dibatasi ke rentang.
export function paginateRows(list, page, perPage) {
  const size = Math.max(1, Number(perPage) || 1)
  const lastPage = Math.max(1, Math.ceil(list.length / size))
  const current = Math.min(Math.max(1, Number(page) || 1), lastPage)
  return {
    data: list.slice((current - 1) * size, current * size),
    meta: { page: current, lastPage, total: list.length },
  }
}

// Baris baru dipilih otomatis; yang berubah tidak.
export const defaultSelection = (rows) =>
  new Set(rows.filter((row) => row.status === 'new').map((row) => row.line))

// Yang dikirim saat Simpan: hanya nomor baris (server menganalisis ulang dari berkas).
export function selectionPayload(rows, selected) {
  const picked = rows.filter((row) => selected.has(row.line) && isSelectable(row))
  const lines = (status) =>
    picked
      .filter((row) => row.status === status)
      .map((row) => row.line)
      .sort((a, b) => a - b)
  return { new: lines('new'), changed: lines('changed') }
}

// Memotong teks panjang untuk tabel; `truncated` memberi tahu bahwa ada sisanya.
export function truncateText(text, max = 200) {
  const chars = [...String(text ?? '')]
  return chars.length > max
    ? { text: chars.slice(0, max).join('').trimEnd() + '…', truncated: true }
    : { text: chars.join(''), truncated: false }
}

// Templat CSV: BOM agar Excel membaca UTF-8, titik koma agar terbuka benar di Excel berbahasa Indonesia.
export const buildFaqTemplateCsv = () =>
  '\uFEFFSKU;QUESTION;ANSWER\r\nBRD-0001;Apakah sudah termasuk kabel?;"Sudah kak, termasuk kabel USB."\r\n'
