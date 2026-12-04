// Klien untuk backend Laravel. Endpoint auth (/login, /logout, /me) sudah ada.
// Endpoint produk & FAQ adalah KONTRAK RENCANA, dibuat di langkah backend berikutnya:
//   GET    /products                  -> { data: [{ id, sku, name }] }
//   GET    /products/{id}/faqs        -> { data: [{ id, product_id, question, answer, updated_at }] }
//   POST   /products/{id}/faqs        -> { data: faq }
//   PUT    /faqs/{id}                 -> { data: faq }
//   DELETE /faqs/{id}                 -> 204
//   GET    /products/{id}/wiring      -> { data: [{ id, product_id, kind: 'image', title, tag, rev, date, format, dimensions, size, note }] }
//   GET    /wiring/{id}/file          -> biner gambar (butuh token, jadi diambil dengan fetch lalu dibuat blob URL)
//   POST   /products/{id}/wiring      -> multipart: title, rev, file (JPG/PNG/WebP/GIF/SVG/HEIC, maks. 15 MB)
//   DELETE /wiring/{id}               -> 204
//   GET    /products/{id}/datasheet   -> { data: { specs: [[label, nilai]], documents: [{ id, kind, title, pages, size, rev, date, lang }] } }
//   GET    /datasheet-documents/{id}/file -> biner PDF
//   POST   /products/{id}/datasheet-documents -> multipart: title, rev, file (PDF, maks. 20 MB)
//   DELETE /datasheet-documents/{id}  -> 204
//   POST   /products                  -> { data: { id, sku, name } }      (semua role kecuali intern)
//   POST   /imports/sku               -> multipart: file (.xlsx/.csv) -> { data: batch }   (analisis; belum menyimpan produk)
//   GET    /imports/{id}              -> { data: batch }
//   GET    /imports/{id}/rows         -> ?status=&warning=1&q=&page=&per_page= -> { data: [row], meta: { current_page, last_page, per_page, total } }
//   PUT    /imports/{id}/selection    -> body { selected, ids: [..] } atau { selected, status: 'new'|'changed'|'all' } -> { data: batch }
//   POST   /imports/{id}/commit       -> { data: batch } dengan result { created, updated, skipped }
//   DELETE /imports/{id}              -> 204 (batalkan pratinjau)
//   POST   /faq-imports/preview       -> multipart: file (.xlsx/.csv) -> { data: { filename, total_rows, counts, warnings, ignored_columns, rows } }  (tanpa menulis apa pun)
//   POST   /faq-imports/commit        -> multipart: file (berkas yang SAMA), new[] dan changed[] (nomor baris terpilih) -> { data: { result: { created, updated, skipped } } }
//   Impor FAQ tidak punya penampung di server: berkas dianalisis ulang saat simpan (lihat docs/IMPORT.md di repo backend).
//   batch: { id, kind, filename, status: 'preview'|'committed'|'discarded', expired, total_rows, counts: { new, same, changed, problem },
//            selected: { new, changed }, warnings, result, expires_at, created_at, committed_at }
//   row:   { id, line, sku, name, status, selected, existing_name, message, warning }
//   PUT    /products/{id}/specs       -> body { specs: [{ label, value }] }
//   GET    /products/{id}/selling     -> { data: [{ id, product_id, type: 'upsell'|'cross', target: { id, sku, name }, pitch, updated_at }] }
//   POST   /products/{id}/selling     -> body { type, target_id, pitch }  (semua role kecuali intern)
//   PUT    /selling/{id}              -> body { type, target_id, pitch }
//   DELETE /selling/{id}              -> 204
//   GET    /users                     -> { data: [user] }  (admin: semua; spv: staf di bawahnya)
//   POST   /users                     -> body { name, login_code (kosong = acak), employee_id, role, password, is_active }
//   PUT    /users/{id}                -> body sama; password kosong = tidak diganti
//   POST   /users/{id}/unlock         -> { data: user }  (buka kunci akun)
//   DELETE /users/{id}                -> 204
//   Masuk memakai { code, password } (kode login, bukan email); sandi sementara -> 403 code=password_change_required

import { ApiError } from './errors.js'
import { tokenStorage } from './token.js'
import { notifyPasswordChange, notifyUnauthorized } from './unauthorized.js'

// Produksi: bawaan "/api" (satu domain dengan frontend lewat Nginx). Pengembangan: backend lokal.
const DEFAULT_API = import.meta.env.PROD ? '/api' : 'http://localhost:8000/api'
const BASE = (import.meta.env.VITE_API_URL || DEFAULT_API).replace(/\/$/, '')

async function request(method, path, body) {
  const headers = { Accept: 'application/json' }
  const token = tokenStorage.get()
  if (token) headers.Authorization = `Bearer ${token}`
  const isForm = typeof FormData !== 'undefined' && body instanceof FormData
  // Untuk FormData, browser mengatur Content-Type (beserta boundary) sendiri.
  if (body !== undefined && !isForm) headers['Content-Type'] = 'application/json'

  let response
  try {
    response = await fetch(BASE + path, {
      method,
      headers,
      body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
    })
  } catch {
    throw new ApiError('Tidak dapat terhubung ke server. Pastikan backend berjalan.', 0)
  }

  if (response.status === 204) return null
  const data = await response.json().catch(() => null)

  if (!response.ok) {
    if (response.status === 401 && path !== '/login') notifyUnauthorized()
    if (response.status === 403 && data?.code === 'password_change_required') notifyPasswordChange()
    throw new ApiError(
      data?.message ?? 'Terjadi kesalahan.',
      response.status,
      data?.errors ?? {},
      data?.code ?? '',
    )
  }
  return data
}

async function requestBlob(path) {
  const headers = {}
  const token = tokenStorage.get()
  if (token) headers.Authorization = `Bearer ${token}`
  let response
  try {
    response = await fetch(BASE + path, { headers })
  } catch {
    throw new ApiError('Tidak dapat terhubung ke server. Pastikan backend berjalan.', 0)
  }
  if (!response.ok) {
    if (response.status === 401) notifyUnauthorized()
    throw new ApiError('File tidak dapat dimuat.', response.status)
  }
  return response.blob()
}

function uploadForm({ title, rev, file }) {
  const form = new FormData()
  form.append('title', title)
  if (rev) form.append('rev', rev)
  form.append('file', file)
  return form
}

export const login = (code, password) => request('POST', '/login', { code, password })
export const logout = () => request('POST', '/logout')
export const logoutAll = () => request('POST', '/logout-all')
export const me = async () => (await request('GET', '/me')).data
export const updateProfile = async (payload) => (await request('PUT', '/me', payload)).data
export const changePassword = (payload) => request('PUT', '/me/password', payload)
export const getOverview = async () => (await request('GET', '/overview')).data
export const listProducts = async () => (await request('GET', '/products')).data
export const listFaqs = async (productId) =>
  (await request('GET', `/products/${productId}/faqs`)).data
export const createFaq = async (productId, payload) =>
  (await request('POST', `/products/${productId}/faqs`, payload)).data
export const updateFaq = async (id, payload) => (await request('PUT', `/faqs/${id}`, payload)).data
export const deleteFaq = (id) => request('DELETE', `/faqs/${id}`)
export const listWiring = async (productId) =>
  (await request('GET', `/products/${productId}/wiring`)).data
export const getWiringImage = (id) => requestBlob(`/wiring/${id}/file`)
export const createWiring = async (productId, payload) =>
  (await request('POST', `/products/${productId}/wiring`, uploadForm(payload))).data
export const deleteWiring = (id) => request('DELETE', `/wiring/${id}`)
export const getDatasheet = async (productId) =>
  (await request('GET', `/products/${productId}/datasheet`)).data
export const downloadDatasheet = (id) => requestBlob(`/datasheet-documents/${id}/file`)
export const createDatasheetDoc = async (productId, payload) =>
  (await request('POST', `/products/${productId}/datasheet-documents`, uploadForm(payload))).data
export const deleteDatasheetDoc = (id) => request('DELETE', `/datasheet-documents/${id}`)
export async function createProduct({ sku, name, specs = [] }) {
  const product = (await request('POST', '/products', { sku, name })).data
  const rows = specs.filter((r) => r.label?.trim() && r.value?.trim())
  if (rows.length) await request('PUT', `/products/${product.id}/specs`, { specs: rows })
  return product
}
export async function importSku(file) {
  const form = new FormData()
  form.append('file', file)
  return (await request('POST', '/imports/sku', form)).data
}
export const getImport = async (id) => (await request('GET', `/imports/${id}`)).data
// Mengembalikan { data: [baris], meta: { current_page, last_page, per_page, total } }.
export async function listImportRows(id, params = {}) {
  const query = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') query.set(key, String(value))
  }
  const suffix = query.toString()
  return request('GET', `/imports/${id}/rows${suffix ? `?${suffix}` : ''}`)
}
export const selectImportRows = async (id, payload) =>
  (await request('PUT', `/imports/${id}/selection`, payload)).data
export const commitImport = async (id) => (await request('POST', `/imports/${id}/commit`)).data
export const discardImport = (id) => request('DELETE', `/imports/${id}`)
// Impor FAQ: pratinjau tidak menulis apa pun; simpan mengirim berkas yang sama + nomor baris terpilih.
export async function previewFaqImport(file) {
  const form = new FormData()
  form.append('file', file)
  return (await request('POST', '/faq-imports/preview', form)).data
}
export async function commitFaqImport(file, { new: newLines = [], changed = [] } = {}) {
  const form = new FormData()
  form.append('file', file)
  for (const line of newLines) form.append('new[]', String(line))
  for (const line of changed) form.append('changed[]', String(line))
  return (await request('POST', '/faq-imports/commit', form)).data.result
}
export const listSelling = async (productId) =>
  (await request('GET', `/products/${productId}/selling`)).data
export const createSelling = async (productId, payload) =>
  (await request('POST', `/products/${productId}/selling`, payload)).data
export const updateSelling = async (id, payload) =>
  (await request('PUT', `/selling/${id}`, payload)).data
export const deleteSelling = (id) => request('DELETE', `/selling/${id}`)
export const listUsers = async () => (await request('GET', '/users')).data
export const createUser = async (payload) => (await request('POST', '/users', payload)).data
export const updateUser = async (id, payload) =>
  (await request('PUT', `/users/${id}`, payload)).data
export const deleteUser = (id) => request('DELETE', `/users/${id}`)
export const unlockUser = async (id) => (await request('POST', `/users/${id}/unlock`)).data
