import { ApiError } from './errors.js'
import { MOCK_ACCOUNTS, buildAccount, toPublicUser } from './mockAccounts.js'
import { MOCK_FAQS, MOCK_PRODUCTS } from './mockData.js'
import { MOCK_DOCUMENTS, MOCK_SPECS, MOCK_WIRING } from './mockFiles.js'
import { MOCK_SELLING } from './mockSelling.js'
import { extOf, todayIso, validateUpload } from '../lib/files.js'
import { cleanSpecs, normalizeSku, validateProduct } from '../lib/products.js'
import {
  ImportFileError,
  MAX_ROWS,
  analyzeSkuRows,
  cleanSku,
  cleanText,
  decodeCsvBytes,
  detectColumns,
  extractRecords,
  formatCount,
  isSelectable,
  parseCsv,
  validateImportFile,
} from '../lib/skuImport.js'
import {
  analyzeFaqRows,
  detectFaqColumns,
  extractFaqRecords,
  planFaqImport,
  summarizeRows,
} from '../lib/faqImport.js'
import { ROLE_LABELS, manageableRoles } from '../lib/roles.js'
import { generateCode, normalizeCode } from '../lib/loginCode.js'
import { validatePasswordChange, validateUser } from '../lib/users.js'
import { makeSimplePdf } from '../lib/pdf.js'
import { validateSelling } from '../lib/selling.js'
import { specsToText } from '../lib/specs.js'
import { tokenStorage } from './token.js'

const FAQ_KEY = 'servolta_mock_faqs'
const PRODUCT_KEY = 'servolta_mock_products'
const SELLING_KEY = 'servolta_mock_selling'
const NAME_KEY = 'servolta_mock_product_names'
let DELAY_MS = 250
const delay = (factor = 1) => new Promise((resolve) => setTimeout(resolve, DELAY_MS * factor))

// Dipakai tes agar tidak menunggu; di aplikasi nilai bawaan (250 ms) meniru jaringan.
export function setMockDelay(ms) {
  DELAY_MS = ms
}

function loadFaqs() {
  try {
    const raw = localStorage.getItem(FAQ_KEY)
    // Data lama di browser masih membawa kategori; FAQ kini tidak punya kategori, jadi dibuang.
    if (raw) return JSON.parse(raw).map(({ category: _category, ...faq }) => faq)
  } catch {
    /* abaikan */
  }
  return structuredClone(MOCK_FAQS)
}

function saveFaqs(list) {
  try {
    localStorage.setItem(FAQ_KEY, JSON.stringify(list))
  } catch {
    /* abaikan */
  }
}

function loadJson(key) {
  try {
    const raw = localStorage.getItem(key)
    return raw ? JSON.parse(raw) : null
  } catch {
    return null
  }
}

function saveJson(key, value) {
  try {
    localStorage.setItem(key, JSON.stringify(value))
  } catch {
    /* abaikan */
  }
}

let faqs = loadFaqs()

// Produk tambahan (dari menu Tambah SKU) disimpan di browser; produk bawaan tetap dari mockData.js.
let extraProducts = loadJson(PRODUCT_KEY) ?? [] // [{ id, sku, name, specs }]
// Nama baru untuk produk bawaan (mockData.js) yang diubah lewat impor SKU: { [id]: nama }.
let nameOverrides = loadJson(NAME_KEY) ?? {}
const allProducts = () => [
  ...MOCK_PRODUCTS.map((p) => (nameOverrides[p.id] ? { ...p, name: nameOverrides[p.id] } : p)),
  ...extraProducts.map(({ id, sku, name }) => ({ id, sku, name })),
]
const specsOf = (id) => extraProducts.find((p) => p.id === id)?.specs ?? MOCK_SPECS[id] ?? []

let selling = loadJson(SELLING_KEY) ?? structuredClone(MOCK_SELLING)

// Wiring & datasheet hanya disimpan di memori (hilang saat halaman dimuat ulang):
// file unggahan tidak bisa disimpan di localStorage. Backend asli menyimpannya di storage privat.
let wiring = structuredClone(MOCK_WIRING)
let documents = structuredClone(MOCK_DOCUMENTS)
const uploads = new Map() // 'w1' / 'd1' -> File
let nextFileId = 1000

// Akun hanya di memori (hilang saat halaman dimuat ulang), agar kata sandi contoh tidak
// tersimpan di browser. Perubahan dari menu Pengguna berlaku selama halaman tidak di-refresh.
let accounts = structuredClone(MOCK_ACCOUNTS)

// `allowTemp`: endpoint yang boleh dipakai walau sandi sementara belum diganti (me, ganti sandi).
function currentUser({ allowTemp = false } = {}) {
  const token = tokenStorage.get() ?? ''
  const found = token.startsWith('mock.')
    ? accounts.find((a) => String(a.id) === token.slice(5))
    : null
  if (!found || !found.is_active) throw new ApiError('Unauthenticated.', 401)
  if (found.must_change_password && !allowTemp) {
    throw new ApiError(
      'Ganti kata sandi sementara Anda terlebih dahulu.',
      403,
      {},
      'password_change_required',
    )
  }
  return toPublicUser(found)
}

function requireFaqWrite() {
  if (!currentUser().permissions.write_faq) {
    throw new ApiError('Role Anda tidak boleh mengubah FAQ.', 403)
  }
}

function validateFaq(payload) {
  const errors = {}
  if (!payload.question?.trim()) errors.question = ['Pertanyaan wajib diisi.']
  if (!payload.answer?.trim()) errors.answer = ['Jawaban wajib diisi.']
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)
}

const LOCKOUT_ATTEMPTS = 10
const LOCKOUT_MS = 15 * 60 * 1000
const FAIL_MESSAGE = 'Kode atau kata sandi salah, atau akun sedang terkunci sementara.'

export async function login(code, password) {
  await delay()
  const found = accounts.find((a) => a.login_code === normalizeCode(code))
  const locked = Boolean(found && found.locked_until > Date.now())

  if (!found || locked || found.password !== password) {
    // Salah sandi berulang mengunci akun sementara (tidak diperpanjang saat sudah terkunci).
    if (found && !locked) {
      found.failed_logins += 1
      if (found.failed_logins >= LOCKOUT_ATTEMPTS) {
        found.failed_logins = 0
        found.locked_until = Date.now() + LOCKOUT_MS
      }
    }
    throw new ApiError(FAIL_MESSAGE, 422, { code: [FAIL_MESSAGE] })
  }
  if (!found.is_active) {
    throw new ApiError('Akun ini dinonaktifkan. Hubungi admin.', 422, {
      code: ['Akun ini dinonaktifkan. Hubungi admin.'],
    })
  }
  found.failed_logins = 0
  found.locked_until = 0
  return { token: `mock.${found.id}`, token_type: 'Bearer', user: toPublicUser(found) }
}

export async function logout() {
  await delay(0.4)
}

export async function me() {
  await delay(0.4)
  return currentUser({ allowTemp: true })
}

export async function updateProfile({ name }) {
  await delay()
  const user = currentUser({ allowTemp: true })
  if (!String(name ?? '').trim()) {
    throw new ApiError('Data tidak valid.', 422, { name: ['Nama wajib diisi.'] })
  }
  const target = accounts.find((a) => a.id === user.id)
  target.name = name.trim()
  return toPublicUser(target)
}

export async function changePassword(payload) {
  await delay()
  const user = currentUser({ allowTemp: true })
  const target = accounts.find((a) => a.id === user.id)
  if (target.password !== payload.current_password) {
    throw new ApiError('Data tidak valid.', 422, {
      current_password: ['Kata sandi saat ini salah.'],
    })
  }
  const errors = validatePasswordChange(payload)
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)

  target.password = payload.password
  target.must_change_password = false
  return { message: 'Kata sandi diubah.', user: toPublicUser(target) }
}

export async function logoutAll() {
  await delay(0.4)
}

export async function listProducts() {
  await delay()
  currentUser()
  return allProducts()
}

export async function getOverview() {
  await delay(0.4)
  currentUser()
  return {
    faq: faqs.length,
    products: allProducts().length,
    wiring: wiring.length,
    datasheet: documents.length,
  }
}

function requireProductsWrite() {
  if (!currentUser().permissions.write_products) {
    throw new ApiError('Role Anda tidak boleh mengunggah atau menghapus dokumen.', 403)
  }
}

function validateUploadPayload(kind, payload) {
  const errors = {}
  if (!payload.title?.trim()) errors.title = ['Judul wajib diisi.']
  const fileError = validateUpload(kind, payload.file)
  if (fileError) errors.file = [fileError]
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)
}

export async function listWiring(productId) {
  await delay()
  currentUser()
  return structuredClone(wiring.filter((w) => w.product_id === productId))
}

// Mengembalikan Blob gambar. Di backend asli: GET dengan token, lalu dibuat blob URL.
export async function getWiringImage(id) {
  await delay(0.5)
  currentUser()
  const file = uploads.get(`w${id}`)
  if (!file) throw new ApiError('Gambar tidak ditemukan.', 404)
  return file
}

export async function createWiring(productId, payload) {
  await delay()
  requireProductsWrite()
  validateUploadPayload('wiring', payload)
  const ext = extOf(payload.file.name)
  const doc = {
    id: nextFileId++,
    product_id: productId,
    kind: 'image',
    title: payload.title.trim(),
    tag: 'Instalasi',
    rev: payload.rev?.trim() || '1',
    date: todayIso(),
    format: ['jpg', 'jpeg'].includes(ext)
      ? 'JPG'
      : ['heic', 'heif'].includes(ext)
        ? 'JPG'
        : ext.toUpperCase(),
    dimensions: '',
    size: payload.file.size,
    note: ['heic', 'heif'].includes(ext)
      ? 'Diunggah sebagai HEIC, diubah otomatis ke JPG oleh server'
      : '',
    previewable: !['heic', 'heif', 'tif', 'tiff'].includes(ext),
  }
  uploads.set(`w${doc.id}`, payload.file)
  wiring = [...wiring, doc]
  return structuredClone(doc)
}

export async function deleteWiring(id) {
  await delay()
  requireProductsWrite()
  wiring = wiring.filter((w) => w.id !== id)
  uploads.delete(`w${id}`)
}

export async function getDatasheet(productId) {
  await delay()
  currentUser()
  return {
    specs: structuredClone(specsOf(productId)),
    documents: structuredClone(documents.filter((d) => d.product_id === productId)),
  }
}

export async function downloadDatasheet(id) {
  await delay(0.5)
  currentUser()
  const stored = uploads.get(`d${id}`)
  if (stored) return stored
  const doc = documents.find((d) => d.id === id)
  const product = allProducts().find((p) => p.id === doc?.product_id)
  if (!doc || !product) throw new ApiError('Dokumen tidak ditemukan.', 404)
  const lines = [
    `Rev. ${doc.rev} - ${doc.lang}`,
    '',
    ...specsToText(product, specsOf(product.id)).split('\n'),
    '',
    '(Dokumen contoh untuk mode mock, bukan datasheet resmi.)',
  ]
  return new Blob([makeSimplePdf(`${doc.title} ${product.sku}`, lines)], {
    type: 'application/pdf',
  })
}

export async function createDatasheetDoc(productId, payload) {
  await delay()
  requireProductsWrite()
  validateUploadPayload('datasheet', payload)
  const doc = {
    id: nextFileId++,
    product_id: productId,
    kind: 'datasheet',
    title: payload.title.trim(),
    pages: null,
    size: payload.file.size,
    rev: payload.rev?.trim() || '1',
    date: todayIso(),
    lang: 'Indonesia',
  }
  uploads.set(`d${doc.id}`, payload.file)
  documents = [...documents, doc]
  return structuredClone(doc)
}

export async function deleteDatasheetDoc(id) {
  await delay()
  requireProductsWrite()
  documents = documents.filter((d) => d.id !== id)
  uploads.delete(`d${id}`)
}

export async function listFaqs(productId) {
  await delay()
  currentUser()
  return faqs.filter((f) => f.product_id === productId).map((f) => ({ ...f }))
}

export async function createFaq(productId, payload) {
  await delay()
  requireFaqWrite()
  validateFaq(payload)
  const created = {
    id: Math.max(0, ...faqs.map((f) => f.id)) + 1,
    product_id: productId,
    question: payload.question.trim(),
    answer: payload.answer.trim(),
    updated_at: new Date().toISOString(),
  }
  faqs = [...faqs, created]
  saveFaqs(faqs)
  return { ...created }
}

export async function updateFaq(id, payload) {
  await delay()
  requireFaqWrite()
  validateFaq(payload)
  const index = faqs.findIndex((f) => f.id === id)
  if (index === -1) throw new ApiError('FAQ tidak ditemukan.', 404)
  const updated = {
    ...faqs[index],
    question: payload.question.trim(),
    answer: payload.answer.trim(),
    updated_at: new Date().toISOString(),
  }
  faqs = faqs.map((f) => (f.id === id ? updated : f))
  saveFaqs(faqs)
  return { ...updated }
}

export async function deleteFaq(id) {
  await delay()
  requireFaqWrite()
  faqs = faqs.filter((f) => f.id !== id)
  saveFaqs(faqs)
}

export async function createProduct(payload) {
  await delay()
  requireProductsWrite()
  const errors = validateProduct(
    payload,
    allProducts().map((p) => p.sku),
  )
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)

  const product = {
    id: Math.max(0, ...allProducts().map((p) => p.id)) + 1,
    sku: normalizeSku(payload.sku),
    name: payload.name.trim(),
    specs: cleanSpecs(payload.specs).specs,
  }
  extraProducts = [...extraProducts, product]
  saveJson(PRODUCT_KEY, extraProducts)
  return { id: product.id, sku: product.sku, name: product.name }
}

// ------------------------------------------------------------------ impor SKU
// Mencerminkan ImportController/SkuImportService di backend (lihat docs/IMPORT.md di repo backend).
// Mode contoh hanya membaca .csv: membaca .xlsx di browser butuh pustaka tambahan.

const IMPORT_TTL_MS = 24 * 60 * 60 * 1000
let imports = new Map()
let nextImportId = 1

const importFileError = (message) => new ApiError(message, 422, { file: [message] })

function importUser() {
  const user = currentUser()
  if (!user.permissions.write_products) {
    throw new ApiError('Role Anda tidak boleh mengelola produk dan dokumen.', 403)
  }
  return user
}

function ownImport(id) {
  const user = importUser()
  const batch = imports.get(Number(id))
  if (!batch) throw new ApiError('Not found.', 404)
  if (batch.userId !== user.id && user.role !== 'admin') {
    throw new ApiError('Impor ini milik pengguna lain.', 403)
  }
  return batch
}

const importExpired = (batch) =>
  batch.status === 'preview' && Date.now() - batch.createdAt > IMPORT_TTL_MS

function assertImportOpen(batch) {
  if (batch.status === 'committed') throw new ApiError('Impor ini sudah disimpan.', 409)
  if (batch.status === 'discarded') throw new ApiError('Impor ini sudah dibatalkan.', 409)
  if (importExpired(batch)) {
    throw new ApiError(
      'Pratinjau sudah kedaluwarsa (lebih dari 24 jam). Unggah ulang berkasnya.',
      409,
    )
  }
}

function importView(batch) {
  const counts = { new: 0, same: 0, changed: 0, problem: 0 }
  const selected = { new: 0, changed: 0 }
  let warnings = 0
  for (const row of batch.rows) {
    counts[row.status]++
    if (row.selected && row.status in selected) selected[row.status]++
    if (row.warning) warnings++
  }
  return {
    id: batch.id,
    kind: 'sku',
    filename: batch.filename,
    status: batch.status,
    expired: importExpired(batch),
    total_rows: batch.totalRows,
    counts,
    selected,
    warnings,
    result: batch.result ? { ...batch.result } : null,
    expires_at: new Date(batch.createdAt + IMPORT_TTL_MS).toISOString(),
    created_at: new Date(batch.createdAt).toISOString(),
    committed_at: batch.committedAt ? new Date(batch.committedAt).toISOString() : null,
  }
}

const importRowView = (row) => ({
  id: row.id,
  line: row.line,
  sku: row.sku,
  name: row.name,
  status: row.status,
  selected: row.selected,
  existing_name: row.existing_name,
  message: row.message,
  warning: row.warning,
})

export async function importSku(file) {
  await delay()
  const user = importUser()
  const invalid = validateImportFile(file)
  if (invalid) throw importFileError(invalid)
  if (!/\.csv$/i.test(file.name)) {
    throw importFileError('Mode contoh hanya bisa membaca .csv. Gunakan backend asli untuk .xlsx.')
  }

  let records
  try {
    const rows = parseCsv(decodeCsvBytes(new Uint8Array(await file.arrayBuffer())))
    records = extractRecords(rows, detectColumns(rows))
  } catch (e) {
    if (e instanceof ImportFileError) throw importFileError(e.message)
    throw e
  }
  if (!records.length) throw importFileError('Tidak ada baris data di bawah judul kolom.')
  if (records.length > MAX_ROWS) {
    throw importFileError(
      `Berkas berisi ${formatCount(records.length)} baris data; batas per impor ${formatCount(MAX_ROWS)} baris. Bagi menjadi beberapa berkas.`,
    )
  }

  const rows = analyzeSkuRows(records, allProducts()).map((row, index) => ({
    id: index + 1,
    ...row,
  }))
  const batch = {
    id: nextImportId++,
    userId: user.id,
    filename: String(file.name).slice(0, 255),
    status: 'preview',
    totalRows: rows.length,
    rows,
    result: null,
    createdAt: Date.now(),
    committedAt: null,
  }
  imports.set(batch.id, batch)
  return importView(batch)
}

export async function getImport(id) {
  await delay(0.4)
  return importView(ownImport(id))
}

export async function listImportRows(id, params = {}) {
  await delay(0.4)
  const batch = ownImport(id)
  const { status = '', warning = '', q = '', page = 1, per_page: perPage = 50 } = params

  const errors = {}
  if (status && !['new', 'same', 'changed', 'problem'].includes(status))
    errors.status = ['Status tidak valid.']
  if (!(Number(perPage) >= 10 && Number(perPage) <= 200))
    errors.per_page = ['Jumlah per halaman harus 10 sampai 200.']
  if (!(Number(page) >= 1)) errors.page = ['Halaman tidak valid.']
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)

  const needle = String(q).trim().toLowerCase()
  const filtered = batch.rows.filter(
    (row) =>
      (!status || row.status === status) &&
      (!warning || row.warning) &&
      (!needle ||
        row.sku.toLowerCase().includes(needle) ||
        row.name.toLowerCase().includes(needle)),
  )
  const size = Number(perPage)
  const current = Number(page)
  return {
    data: filtered.slice((current - 1) * size, current * size).map(importRowView),
    meta: {
      current_page: current,
      last_page: Math.max(1, Math.ceil(filtered.length / size)),
      per_page: size,
      total: filtered.length,
    },
  }
}

export async function selectImportRows(id, payload = {}) {
  await delay(0.4)
  const batch = ownImport(id)

  const errors = {}
  if (typeof payload.selected !== 'boolean')
    errors.selected = ['Tentukan baris dipilih atau tidak.']
  const hasIds = Array.isArray(payload.ids) && payload.ids.length > 0
  if (!hasIds && !payload.status) errors.ids = ['Sebutkan baris yang dipilih.']
  if (payload.status && !['new', 'changed', 'all'].includes(payload.status)) {
    errors.status = ['Status pilihan tidak valid.']
  }
  if (hasIds && payload.ids.length > 1000) {
    errors.ids = ['Maksimal 1.000 baris sekali pilih; gunakan pilihan per status.']
  }
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)

  assertImportOpen(batch)
  const ids = hasIds ? new Set(payload.ids.map(Number)) : null
  for (const row of batch.rows) {
    if (!isSelectable(row)) continue
    if (ids && !ids.has(row.id)) continue
    if (payload.status && payload.status !== 'all' && row.status !== payload.status) continue
    row.selected = payload.selected
  }
  return importView(batch)
}

export async function commitImport(id) {
  await delay()
  const batch = ownImport(id)
  assertImportOpen(batch)

  const chosen = batch.rows.filter((row) => row.selected && isSelectable(row))
  if (!chosen.length) throw new ApiError('Belum ada baris yang dipilih.', 422)

  let created = 0
  let updated = 0
  let skipped = 0
  for (const row of chosen) {
    const current = allProducts().find((p) => cleanSku(p.sku) === cleanSku(row.sku))
    if (row.status === 'new') {
      if (current) {
        skipped++ // SKU ini sudah dibuat sejak pratinjau
        continue
      }
      extraProducts = [
        ...extraProducts,
        {
          id: Math.max(0, ...allProducts().map((p) => p.id)) + 1,
          sku: row.sku,
          name: row.name,
          specs: [],
        },
      ]
      created++
    } else if (!current || cleanText(current.name) === row.name) {
      skipped++
    } else if (extraProducts.some((p) => p.id === current.id)) {
      extraProducts = extraProducts.map((p) => (p.id === current.id ? { ...p, name: row.name } : p))
      updated++
    } else {
      nameOverrides = { ...nameOverrides, [current.id]: row.name }
      updated++
    }
  }
  saveJson(PRODUCT_KEY, extraProducts)
  saveJson(NAME_KEY, nameOverrides)

  batch.status = 'committed'
  batch.committedAt = Date.now()
  batch.result = { created, updated, skipped }
  return importView(batch)
}

export async function discardImport(id) {
  await delay(0.4)
  const batch = ownImport(id)
  if (batch.status === 'committed') {
    throw new ApiError('Impor yang sudah disimpan tidak bisa dibatalkan.', 409)
  }
  if (batch.status === 'discarded') throw new ApiError('Impor ini sudah dibatalkan.', 409)
  batch.rows = []
  batch.status = 'discarded'
  return null
}

// ------------------------------------------------------------------ impor FAQ
// Mencerminkan FaqImportController/FaqImportService di backend: tanpa penampung; berkas dianalisis ulang saat
// simpan. Mode contoh hanya membaca .csv.

async function readFaqCsv(file) {
  const invalid = validateImportFile(file)
  if (invalid) throw importFileError(invalid)
  if (!/\.csv$/i.test(file.name)) {
    throw importFileError('Mode contoh hanya bisa membaca .csv. Gunakan backend asli untuk .xlsx.')
  }

  let records
  let ignored
  try {
    const rows = parseCsv(decodeCsvBytes(new Uint8Array(await file.arrayBuffer())))
    const columns = detectFaqColumns(rows)
    records = extractFaqRecords(rows, columns)
    ignored = columns.ignored
  } catch (e) {
    if (e instanceof ImportFileError) throw importFileError(e.message)
    throw e
  }
  if (!records.length) throw importFileError('Tidak ada baris data di bawah judul kolom.')
  if (records.length > MAX_ROWS) {
    throw importFileError(
      `Berkas berisi ${formatCount(records.length)} baris data; batas per impor ${formatCount(MAX_ROWS)} baris. Bagi menjadi beberapa berkas.`,
    )
  }
  return { records, ignored }
}

export async function previewFaqImport(file) {
  await delay()
  requireFaqWrite()
  const { records, ignored } = await readFaqCsv(file)

  const rows = analyzeFaqRows(records, allProducts(), faqs)
  const { counts, warnings } = summarizeRows(rows)
  return {
    filename: String(file.name).slice(0, 255),
    total_rows: rows.length,
    counts,
    warnings,
    ignored_columns: ignored,
    rows,
  }
}

export async function commitFaqImport(file, payload = {}) {
  await delay()
  requireFaqWrite()

  const lists = { new: payload.new ?? [], changed: payload.changed ?? [] }
  const errors = {}
  for (const [key, list] of Object.entries(lists)) {
    if (!Array.isArray(list) || !list.every((n) => Number.isInteger(n) && n >= 1)) {
      errors[key] = ['Nomor baris harus berupa angka.']
    } else if (new Set(list).size !== list.length) errors[key] = ['Nomor baris tidak boleh ganda.']
    else if (list.length > MAX_ROWS) errors[key] = ['Terlalu banyak baris dipilih.']
  }
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)
  if (!lists.new.length && !lists.changed.length) {
    throw new ApiError('Belum ada baris yang dipilih.', 422)
  }

  // Dianalisis ulang terhadap keadaan SAAT INI, lalu hanya baris yang statusnya masih sama yang ditulis.
  const { records } = await readFaqCsv(file)
  const products = allProducts()
  const rows = analyzeFaqRows(records, products, faqs)
  const plan = planFaqImport(rows, lists.new, lists.changed, products)

  const now = new Date().toISOString()
  const updates = new Map(plan.updates.map((u) => [u.id, u]))
  let nextId = Math.max(0, ...faqs.map((f) => f.id)) + 1
  const added = plan.inserts.map((insert) => ({ id: nextId++, ...insert, updated_at: now }))
  faqs = [
    ...faqs.map((f) =>
      updates.has(f.id)
        ? {
            ...f,
            question: updates.get(f.id).question,
            answer: updates.get(f.id).answer,
            updated_at: now,
          }
        : f,
    ),
    ...added,
  ]
  saveFaqs(faqs)

  return { created: added.length, updated: plan.updates.length, skipped: plan.skipped }
}

function requireSellingWrite() {
  if (!currentUser().permissions.write_selling) {
    throw new ApiError('Role Anda tidak boleh mengubah upselling dan cross selling.', 403)
  }
}

function sellingView(entry) {
  const target = allProducts().find((p) => p.id === entry.target_id)
  return target ? { ...entry, target: { id: target.id, sku: target.sku, name: target.name } } : null
}

export async function listSelling(productId) {
  await delay()
  currentUser()
  return selling
    .filter((e) => e.product_id === productId)
    .map(sellingView)
    .filter(Boolean)
}

export async function createSelling(productId, payload) {
  await delay()
  requireSellingWrite()
  if (!allProducts().some((p) => p.id === productId))
    throw new ApiError('Produk tidak ditemukan.', 404)
  const errors = validateSelling(payload, {
    productId,
    products: allProducts(),
    existing: selling.filter((e) => e.product_id === productId),
  })
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)

  const created = {
    id: Math.max(0, ...selling.map((e) => e.id)) + 1,
    product_id: productId,
    type: payload.type,
    target_id: Number(payload.target_id),
    pitch: payload.pitch.trim(),
    updated_at: new Date().toISOString(),
  }
  selling = [...selling, created]
  saveJson(SELLING_KEY, selling)
  return sellingView(created)
}

export async function updateSelling(id, payload) {
  await delay()
  requireSellingWrite()
  const current = selling.find((e) => e.id === id)
  if (!current) throw new ApiError('Data tidak ditemukan.', 404)
  const errors = validateSelling(payload, {
    productId: current.product_id,
    products: allProducts(),
    existing: selling.filter((e) => e.product_id === current.product_id && e.id !== id),
  })
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)

  const updated = {
    ...current,
    type: payload.type,
    target_id: Number(payload.target_id),
    pitch: payload.pitch.trim(),
    updated_at: new Date().toISOString(),
  }
  selling = selling.map((e) => (e.id === id ? updated : e))
  saveJson(SELLING_KEY, selling)
  return sellingView(updated)
}

export async function deleteSelling(id) {
  await delay()
  requireSellingWrite()
  selling = selling.filter((e) => e.id !== id)
  saveJson(SELLING_KEY, selling)
}

function requireManageUsers() {
  const user = currentUser()
  if (!user.permissions.manage_users) {
    throw new ApiError('Role Anda tidak boleh mengelola pengguna.', 403)
  }
  return user
}

// Akun sendiri tidak diubah dari menu ini, dan hanya role yang boleh dikelola yang bisa disentuh.
function manageableTarget(actor, id) {
  const target = accounts.find((a) => a.id === id)
  if (!target) throw new ApiError('Pengguna tidak ditemukan.', 404)
  if (target.id === actor.id) {
    throw new ApiError('Akun Anda sendiri tidak bisa diubah dari menu pengguna.', 403)
  }
  if (!manageableRoles(actor.role).includes(target.role)) {
    throw new ApiError('Role Anda tidak boleh mengelola akun ini.', 403)
  }
  return target
}

export async function listUsers() {
  await delay()
  const actor = requireManageUsers()
  const roles = manageableRoles(actor.role)
  return accounts
    .filter((a) => roles.includes(a.role))
    .sort((a, b) => a.name.localeCompare(b.name) || a.id - b.id)
    .map(toPublicUser)
}

function uniqueCode() {
  const taken = new Set(accounts.map((a) => a.login_code))
  let code
  do code = generateCode()
  while (taken.has(code))
  return code
}

const employeeIdOf = (value) => (String(value ?? '').trim() ? Number(value) : null)

export async function createUser(payload) {
  await delay()
  const actor = requireManageUsers()
  // Seperti server: kode yang dikosongkan dibuat acak.
  const code = normalizeCode(payload.login_code) || uniqueCode()
  const errors = validateUser(
    { ...payload, login_code: code },
    {
      actorRole: actor.role,
      otherCodes: accounts.map((a) => a.login_code),
      otherEmployeeIds: accounts.map((a) => a.employee_id).filter(Boolean),
    },
  )
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)

  const created = buildAccount({
    id: Math.max(0, ...accounts.map((a) => a.id)) + 1,
    role: payload.role,
    name: payload.name.trim(),
    login_code: code,
    employee_id: employeeIdOf(payload.employee_id),
    password: payload.password,
    is_active: payload.is_active !== false,
    must_change_password: true, // sandi dari admin hanya sementara
  })
  accounts = [...accounts, created]
  return toPublicUser(created)
}

export async function updateUser(id, payload) {
  await delay()
  const actor = requireManageUsers()
  const target = manageableTarget(actor, id)
  const errors = validateUser(payload, {
    actorRole: actor.role,
    otherCodes: accounts.filter((a) => a.id !== id).map((a) => a.login_code),
    otherEmployeeIds: accounts
      .filter((a) => a.id !== id)
      .map((a) => a.employee_id)
      .filter(Boolean),
    isEdit: true,
  })
  if (Object.keys(errors).length) throw new ApiError('Data tidak valid.', 422, errors)

  const updated = {
    ...buildAccount({
      id,
      role: payload.role,
      name: payload.name.trim(),
      login_code: normalizeCode(payload.login_code),
      employee_id: employeeIdOf(payload.employee_id),
      password: payload.password ? payload.password : target.password,
      is_active: payload.is_active ?? target.is_active,
      // reset oleh admin: wajib diganti saat masuk berikutnya
      must_change_password: payload.password ? true : target.must_change_password,
    }),
    failed_logins: target.failed_logins,
    locked_until: target.locked_until,
  }
  accounts = accounts.map((a) => (a.id === id ? updated : a))
  return toPublicUser(updated)
}

export async function unlockUser(id) {
  await delay()
  const actor = requireManageUsers()
  const target = manageableTarget(actor, id)
  target.failed_logins = 0
  target.locked_until = 0
  return toPublicUser(target)
}

export async function deleteUser(id) {
  await delay()
  const actor = requireManageUsers()
  manageableTarget(actor, id)
  accounts = accounts.filter((a) => a.id !== id)
}

// Hanya ada di mode contoh: dipakai halaman login untuk tombol "masuk sebagai ...".
export function listDemoAccounts() {
  return structuredClone(MOCK_ACCOUNTS)
}

export function resetMock() {
  try {
    localStorage.removeItem(FAQ_KEY)
    localStorage.removeItem(PRODUCT_KEY)
    localStorage.removeItem(SELLING_KEY)
    localStorage.removeItem(NAME_KEY)
  } catch {
    /* abaikan */
  }
  faqs = structuredClone(MOCK_FAQS)
  wiring = structuredClone(MOCK_WIRING)
  documents = structuredClone(MOCK_DOCUMENTS)
  uploads.clear()
  extraProducts = []
  nameOverrides = {}
  imports = new Map()
  nextImportId = 1
  selling = structuredClone(MOCK_SELLING)
  accounts = structuredClone(MOCK_ACCOUNTS)
}
