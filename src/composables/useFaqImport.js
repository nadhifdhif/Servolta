import { computed, ref, shallowRef } from 'vue'
import {
  defaultSelection,
  filterRows,
  paginateRows,
  selectionPayload,
  summarizeRows,
} from '../lib/faqImport.js'
import {
  DEFAULT_PER_PAGE,
  PER_PAGE_OPTIONS,
  isSelectable,
  validateImportFile,
} from '../lib/skuImport.js'

const messageOf = (e) => e?.message || 'Terjadi kesalahan.'

// Keadaan dan aksi halaman Impor FAQ: unggah -> pratinjau -> pilih -> simpan.
//
// Tidak ada yang disimpan di server sebelum Simpan: hasil analisis (semua baris) dipegang di sini, dan
// menyaring, mencari, membuka halaman, serta mencentang dikerjakan di browser tanpa memanggil server.
// Saat Simpan, berkas yang SAMA dikirim lagi bersama nomor baris yang dicentang; server menganalisis ulang
// terhadap database saat itu dan hanya menulis baris yang statusnya masih sama.
//
// `getApi` mengembalikan klien API (real.js atau mock.js) saat dipanggil, supaya modul ini tidak mengimpor
// ../api dan bisa dites di Node.
export function useFaqImport(getApi) {
  const file = ref(null) // berkas yang dipratinjau (dikirim lagi saat Simpan)
  const preview = shallowRef(null) // hasil analisis server; tidak diubah, jadi tidak perlu reaktivitas dalam
  const selected = ref(new Set()) // nomor baris yang dicentang
  const result = ref(null) // { created, updated, skipped } setelah Simpan
  const status = ref('')
  const query = ref('')
  const warningOnly = ref(false)
  const perPage = ref(DEFAULT_PER_PAGE)
  const page = ref(1)
  const uploading = ref(false)
  const busy = ref(false)
  const fileError = ref('')
  const error = ref('')

  const rows = computed(() => preview.value?.rows ?? [])
  const summary = computed(() => summarizeRows(rows.value))
  const counts = computed(() => summary.value.counts)
  const warnings = computed(() => summary.value.warnings)
  const ignoredColumns = computed(() => preview.value?.ignored_columns ?? [])

  const filtered = computed(() =>
    filterRows(rows.value, {
      status: status.value,
      query: query.value,
      warningOnly: warningOnly.value,
    }),
  )
  const paged = computed(() => paginateRows(filtered.value, page.value, perPage.value))
  const pageRows = computed(() => paged.value.data)
  const meta = computed(() => paged.value.meta)

  const selectedCounts = computed(() => {
    const out = { new: 0, changed: 0 }
    for (const row of rows.value) {
      if (selected.value.has(row.line) && isSelectable(row)) out[row.status]++
    }
    return out
  })
  const selectedTotal = computed(() => selectedCounts.value.new + selectedCounts.value.changed)

  const isPreview = computed(() => preview.value !== null && result.value === null)
  const isDone = computed(() => result.value !== null)
  const canCommit = computed(() => isPreview.value && selectedTotal.value > 0 && !busy.value)

  function reset() {
    file.value = null
    preview.value = null
    selected.value = new Set()
    result.value = null
    status.value = ''
    query.value = ''
    warningOnly.value = false
    page.value = 1
    fileError.value = ''
    error.value = ''
  }

  async function analyze(candidate) {
    fileError.value = validateImportFile(candidate)
    if (fileError.value) return false

    uploading.value = true
    error.value = ''
    try {
      const data = await getApi().previewFaqImport(candidate)
      file.value = candidate
      preview.value = data
      selected.value = defaultSelection(data.rows)
      result.value = null
      status.value = ''
      query.value = ''
      warningOnly.value = false
      page.value = 1
      return true
    } catch (e) {
      fileError.value = e?.errors?.file?.[0] ?? messageOf(e)
      return false
    } finally {
      uploading.value = false
    }
  }

  function setStatus(next) {
    status.value = next
    page.value = 1
  }

  function setQuery(text) {
    query.value = text
    page.value = 1
  }

  function setWarningOnly(flag) {
    warningOnly.value = Boolean(flag)
    page.value = 1
  }

  // Hanya nilai dari PER_PAGE_OPTIONS (10 sampai 200); kembali ke halaman 1.
  function setPerPage(size) {
    const next = Number(size)
    if (!PER_PAGE_OPTIONS.includes(next) || next === perPage.value) return
    perPage.value = next
    page.value = 1
  }

  function goTo(target) {
    page.value = Math.min(Math.max(1, Number(target) || 1), meta.value.lastPage)
  }

  function toggle(row) {
    if (!isPreview.value || busy.value || !isSelectable(row)) return false
    const next = new Set(selected.value)
    if (next.has(row.line)) next.delete(row.line)
    else next.add(row.line)
    selected.value = next
    return true
  }

  // statusKey: 'new' | 'changed' | 'all'. Berlaku untuk SEMUA baris berstatus itu, bukan hanya halaman ini.
  function selectStatus(statusKey, flag) {
    if (!isPreview.value || busy.value) return false
    const next = new Set(selected.value)
    for (const row of rows.value) {
      if (!isSelectable(row)) continue
      if (statusKey !== 'all' && row.status !== statusKey) continue
      if (flag) next.add(row.line)
      else next.delete(row.line)
    }
    selected.value = next
    return true
  }

  async function commit() {
    if (!canCommit.value) return false
    busy.value = true
    error.value = ''
    try {
      result.value = await getApi().commitFaqImport(
        file.value,
        selectionPayload(rows.value, selected.value),
      )
      return true
    } catch (e) {
      error.value = messageOf(e)
      return false
    } finally {
      busy.value = false
    }
  }

  return {
    file,
    preview,
    selected,
    result,
    status,
    query,
    warningOnly,
    perPage,
    page,
    uploading,
    busy,
    fileError,
    error,
    rows,
    counts,
    warnings,
    ignoredColumns,
    filtered,
    pageRows,
    meta,
    selectedCounts,
    selectedTotal,
    isPreview,
    isDone,
    canCommit,
    analyze,
    setStatus,
    setQuery,
    setWarningOnly,
    setPerPage,
    goTo,
    toggle,
    selectStatus,
    commit,
    reset,
  }
}
