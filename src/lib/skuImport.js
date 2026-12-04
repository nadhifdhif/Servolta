// Logika murni impor SKU dari Excel/CSV di sisi frontend.
//
// Dua kegunaan:
//   1. Pembantu tampilan (label status, format angka, halaman, validasi berkas sebelum diunggah).
//   2. Cermin dari backend (app/Support/SkuImportAnalyzer.php) yang dipakai MODE CONTOH untuk membaca
//      CSV dan menentukan status baris. Di mode sungguhan, semua itu dikerjakan server; aturan
//      keduanya harus tetap sama (ada tes dengan kasus yang sama di sisi masing-masing).

export const MAX_ROWS = 5000
export const MAX_FILE_BYTES = 5 * 1024 * 1024
export const MAX_FILE_MB = MAX_FILE_BYTES / (1024 * 1024)
export const ACCEPT = '.xlsx,.csv'
// Pilihan jumlah baris per halaman pada pratinjau (server menerima 10 sampai 200).
export const PER_PAGE_OPTIONS = [10, 25, 50, 100, 200]
export const DEFAULT_PER_PAGE = 50

export const SKU_PATTERN = /^[A-Z0-9][A-Z0-9._\-/]*$/
export const SKU_MAX = 50
export const NAME_MAX = 300

export const STATUS_LABELS = {
  new: 'Baru',
  same: 'Sama',
  changed: 'Berubah',
  problem: 'Bermasalah',
}

// Hanya baris baru dan berubah yang bisa dicentang.
export const isSelectable = (row) => row?.status === 'new' || row?.status === 'changed'

export class ImportFileError extends Error {
  constructor(message) {
    super(message)
    this.name = 'ImportFileError'
  }
}

// ---------------------------------------------------------------- tampilan

export const formatCount = (n) => new Intl.NumberFormat('id-ID').format(Number(n) || 0)

// Tab filter beserta jumlahnya, dari `batch.counts`.
export function statusTabs(batch) {
  const counts = batch?.counts ?? {}
  return [
    { key: '', label: 'Semua', count: batch?.total_rows ?? 0 },
    ...['new', 'changed', 'same', 'problem'].map((key) => ({
      key,
      label: STATUS_LABELS[key],
      count: counts[key] ?? 0,
    })),
  ]
}

// Nomor halaman yang ditampilkan, mis. [1, '…', 4, 5, 6, '…', 52].
export function pageWindow(page, last, around = 1) {
  if (!(last > 1)) return last === 1 ? [1] : []
  const keep = new Set([1, last])
  for (let p = page - around; p <= page + around; p++) if (p >= 1 && p <= last) keep.add(p)
  const sorted = [...keep].sort((a, b) => a - b)
  const out = []
  sorted.forEach((p, i) => {
    if (i > 0 && p - sorted[i - 1] > 1) out.push('…')
    out.push(p)
  })
  return out
}

// Mengembalikan pesan kesalahan, atau '' bila berkas boleh diunggah.
export function validateImportFile(file) {
  if (!file) return 'Pilih berkas .xlsx atau .csv terlebih dahulu.'
  const name = String(file.name ?? '')
  const ext = name.includes('.') ? name.split('.').pop().toLowerCase() : ''
  if (!['xlsx', 'csv'].includes(ext)) return 'Format berkas harus .xlsx atau .csv.'
  if (!(file.size > 0)) return 'Berkas kosong.'
  if (file.size > MAX_FILE_BYTES) return `Ukuran berkas maksimal ${MAX_FILE_MB} MB.`
  return ''
}

// Templat CSV: BOM agar Excel membaca UTF-8, titik koma agar terbuka benar di Excel berbahasa Indonesia.
export const buildTemplateCsv = () =>
  '\uFEFFSKU;Nama Produk\r\nBRD-0001;Contoh nama produk\r\nBRD-0002;Contoh nama produk lain\r\n'

// ---------------------------------------------------------- pembersihan nilai

// Karakter lebar-nol dibuang; spasi, tab, baris baru, dan spasi khusus (NBSP dsb.) menjadi satu spasi.
export const cleanText = (value) =>
  String(value ?? '')
    .replace(/[\u200B-\u200D\u2060\uFEFF]/g, '')
    .replace(/\s+/g, ' ')
    .trim()

// Huruf besar khusus ASCII (sama dengan strtoupper di PHP).
export const cleanSku = (value) => cleanText(value).replace(/[a-z]/g, (c) => c.toUpperCase())

// Kunci kemiripan: pemisah dibuang, nol di depan angka (setelah huruf) dihapus.
export const similarKey = (sku) =>
  String(sku ?? '')
    .replace(/[a-z]/g, (c) => c.toUpperCase())
    .replace(/[^A-Z0-9]/g, '')
    .replace(/(?<=[A-Z])0+(?=[0-9])/g, '')

const lengthOf = (text) => [...text].length

// ---------------------------------------------------------------------- CSV

// Teks CSV dari byte berkas: UTF-8 (dengan/tanpa BOM), UTF-16, atau Windows-1252.
export function decodeCsvBytes(bytes) {
  const view = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes)
  if (view[0] === 0xff && view[1] === 0xfe) return new TextDecoder('utf-16le').decode(view.slice(2))
  if (view[0] === 0xfe && view[1] === 0xff) return new TextDecoder('utf-16be').decode(view.slice(2))
  try {
    return new TextDecoder('utf-8', { fatal: true }).decode(view).replace(/^\uFEFF/, '')
  } catch {
    return new TextDecoder('windows-1252').decode(view)
  }
}

// Pemisah dipilih dari beberapa baris pertama: yang jumlahnya SAMA di setiap baris (di luar tanda kutip).
export function detectDelimiter(text) {
  const order = ['\t', ';', ',', '|']
  const perLine = []
  let counts = Object.fromEntries(order.map((d) => [d, 0]))
  let inQuotes = false
  const sum = (c) => order.reduce((total, d) => total + c[d], 0)

  for (const char of text.slice(0, 8000)) {
    if (char === '"') inQuotes = !inQuotes
    else if (!inQuotes && char === '\n') {
      if (sum(counts) > 0) perLine.push(counts)
      counts = Object.fromEntries(order.map((d) => [d, 0]))
      if (perLine.length >= 5) break
    } else if (!inQuotes && char in counts) counts[char]++
  }
  if (!perLine.length && sum(counts) > 0) perLine.push(counts)

  for (const candidate of order) {
    const values = perLine.map((c) => c[candidate])
    if (values.length && Math.min(...values) > 0 && new Set(values).size === 1) return candidate
  }

  const totals = Object.fromEntries(order.map((d) => [d, perLine.reduce((t, c) => t + c[d], 0)]))
  const best = order.reduce((a, b) => (totals[b] > totals[a] ? b : a))
  return totals[best] > 0 ? best : ','
}

// Mengurai CSV (RFC 4180: kutip ganda, kutip di dalam kolom dengan "", baris baru di dalam kutipan).
// Hasil: [{ line, cells }] (line = nomor rekaman mulai 1; baris kosong dilewati).
export function parseCsv(input, { maxRows = MAX_ROWS + 50 } = {}) {
  const text = String(input ?? '')
    .replace(/^\uFEFF/, '')
    .replace(/\r\n?/g, '\n')
  const delimiter = detectDelimiter(text)

  const records = []
  let cells = []
  let field = ''
  let inQuotes = false
  let fieldStarted = false

  const endField = () => {
    cells.push(field)
    field = ''
    fieldStarted = false
  }
  const endRecord = () => {
    endField()
    records.push(cells)
    cells = []
  }

  for (let i = 0; i < text.length; i++) {
    const char = text[i]
    if (inQuotes) {
      if (char === '"') {
        if (text[i + 1] === '"') {
          field += '"'
          i++
        } else inQuotes = false
      } else field += char
    } else if (char === '"' && !fieldStarted) {
      inQuotes = true
      fieldStarted = true
    } else if (char === delimiter) endField()
    else if (char === '\n') endRecord()
    else {
      field += char
      fieldStarted = true
    }
  }
  if (field !== '' || fieldStarted || cells.length) endRecord()

  const rows = []
  records.forEach((record, index) => {
    if (record.every((cell) => cell.trim() === '')) return
    rows.push({ line: index + 1, cells: record })
  })
  if (rows.length > maxRows) throw new ImportFileError('Berkas berisi terlalu banyak baris.')
  return rows
}

// ------------------------------------------------------------- judul kolom

const SKU_HEADERS = ['sku', 'kode', 'kodesku', 'kodebarang', 'kodeproduk', 'kodeitem']
const NAME_HEADERS = [
  'name',
  'nama',
  'namabarang',
  'namaproduk',
  'namaitem',
  'productname',
  'itemname',
]
const HEADER_SEARCH_ROWS = 20

const headerKey = (text) =>
  cleanText(text)
    .toLowerCase()
    .replace(/[^a-z0-9]/g, '')

// Mencari baris judul dan kolom SKU/nama: { header (nomor baris), sku, name } (kolom mulai 0).
export function detectColumns(rows) {
  for (const { line, cells } of rows.slice(0, HEADER_SEARCH_ROWS)) {
    let sku = null
    let name = null
    cells.forEach((text, col) => {
      const key = headerKey(text)
      if (sku === null && SKU_HEADERS.includes(key)) sku = col
      else if (name === null && NAME_HEADERS.includes(key)) name = col
    })
    if (sku !== null && name !== null) return { header: line, sku, name }
  }

  const first = (rows[0]?.cells ?? [])
    .map(cleanText)
    .filter((h) => h !== '')
    .slice(0, 6)
  const seen = first.length
    ? ` Judul yang terbaca di baris pertama: ${first.map((h) => `"${h.length > 30 ? h.slice(0, 29) + '…' : h}"`).join(', ')}.`
    : ''
  throw new ImportFileError(
    `Kolom SKU dan Nama Produk tidak ditemukan.${seen} Beri judul kolom "SKU" dan "Nama Produk".`,
  )
}

// Baris data di bawah judul; baris dengan SKU dan nama sama-sama kosong dilewati.
export function extractRecords(rows, columns) {
  const records = []
  for (const { line, cells } of rows) {
    if (line <= columns.header) continue
    const sku = cleanSku(cells[columns.sku] ?? '')
    const name = cleanText(cells[columns.name] ?? '')
    if (sku === '' && name === '') continue
    records.push({ line, sku, name })
  }
  return records
}

// ----------------------------------------------------------------- analisis

function formatProblem(sku, name) {
  if (sku === '') return 'SKU kosong.'
  if (name === '') return 'Nama produk kosong.'
  if (lengthOf(sku) > SKU_MAX) return `SKU lebih dari ${SKU_MAX} karakter.`
  if (!SKU_PATTERN.test(sku)) {
    return 'SKU hanya boleh huruf, angka, titik, garis bawah, strip, dan garis miring.'
  }
  if (lengthOf(name) > NAME_MAX) return `Nama produk lebih dari ${NAME_MAX} karakter.`
  return null
}

function duplicateProblem(group) {
  if (new Set(group.map((r) => r.name)).size === 1) return null
  const lines = group.map((r) => r.line)
  return `SKU muncul di baris ${lines.slice(0, 5).join(', ')}${lines.length > 5 ? ', …' : ''} dengan nama berbeda.`
}

function warningFor(sku, name, skuIndex, nameIndex) {
  const notes = []
  const similar = [...(skuIndex.get(similarKey(sku)) ?? [])].filter((other) => other !== sku)
  if (similar.length) notes.push(`Mirip dengan SKU ${similar.slice(0, 2).join(', ')}`)
  const sameName = [...(nameIndex.get(name.toLowerCase()) ?? [])].filter((other) => other !== sku)
  if (sameName.length) notes.push(`Nama sama dengan SKU ${sameName.slice(0, 2).join(', ')}`)
  if (!notes.length) return null
  const joined = notes.join('; ')
  return lengthOf(joined) > 250 ? [...joined].slice(0, 249).join('') + '…' : joined
}

const addTo = (map, key, value) => {
  if (!map.has(key)) map.set(key, new Set())
  map.get(key).add(value)
}

// Status tiap baris terhadap produk yang sudah ada. `existing`: [{ id, sku, name }].
// Mengembalikan [{ line, sku, name, status, selected, existing_id, existing_name, message, warning }].
export function analyzeSkuRows(records, existing) {
  const bySku = new Map(existing.map((p) => [cleanSku(p.sku), p]))

  const occurrences = new Map()
  for (const record of records) {
    if (record.sku === '') continue
    if (!occurrences.has(record.sku)) occurrences.set(record.sku, [])
    occurrences.get(record.sku).push(record)
  }

  const skuIndex = new Map()
  const nameIndex = new Map()
  for (const [sku, product] of bySku) {
    addTo(skuIndex, similarKey(sku), sku)
    addTo(nameIndex, cleanText(product.name).toLowerCase(), sku)
  }
  for (const record of records) {
    if (formatProblem(record.sku, record.name) === null) {
      addTo(skuIndex, similarKey(record.sku), record.sku)
      addTo(nameIndex, record.name.toLowerCase(), record.sku)
    }
  }

  const firstLine = new Map()
  return records.map(({ line, sku, name }) => {
    const base = {
      line,
      sku: [...sku].slice(0, 255).join(''),
      name: [...name].slice(0, 500).join(''),
      selected: false,
      existing_id: null,
      existing_name: null,
      message: null,
      warning: null,
    }

    let problem = formatProblem(sku, name)
    if (problem === null && occurrences.get(sku).length > 1) {
      problem = duplicateProblem(occurrences.get(sku))
    }
    if (problem !== null) return { ...base, status: 'problem', message: problem }

    if (occurrences.get(sku).length > 1 && firstLine.has(sku)) {
      return {
        ...base,
        status: 'same',
        message: `Duplikat dalam berkas (sama dengan baris ${firstLine.get(sku)}), dilewati.`,
      }
    }
    firstLine.set(sku, line)

    const found = bySku.get(sku)
    if (!found) {
      return {
        ...base,
        status: 'new',
        selected: true,
        warning: warningFor(sku, name, skuIndex, nameIndex),
      }
    }
    if (cleanText(found.name) === name) return { ...base, status: 'same', existing_id: found.id }
    return {
      ...base,
      status: 'changed',
      existing_id: found.id,
      existing_name: [...cleanText(found.name)].slice(0, 255).join(''),
      message: 'Nama berbeda dari yang tersimpan.',
    }
  })
}
