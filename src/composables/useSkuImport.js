import { computed, ref } from 'vue'
import {
  DEFAULT_PER_PAGE,
  PER_PAGE_OPTIONS,
  isSelectable,
  validateImportFile,
} from '../lib/skuImport.js'

const messageOf = (e) => e?.message || 'Terjadi kesalahan.'

// Keadaan dan aksi halaman Impor SKU: unggah -> pratinjau (berhalaman, difilter) -> pilih -> simpan.
//
// `getApi` mengembalikan klien API (real.js atau mock.js) saat dipanggil. Modul ini sengaja tidak
// mengimpor ../api, supaya bisa dites di Node dan tidak bergantung pada mode aplikasi.
export function useSkuImport(getApi) {
  const batch = ref(null)
  const rows = ref([])
  const meta = ref({ page: 1, lastPage: 1, total: 0 })
  const status = ref('')
  const query = ref('')
  const warningOnly = ref(false)
  const perPage = ref(DEFAULT_PER_PAGE)
  const uploading = ref(false)
  const loadingRows = ref(false)
  const busy = ref(false) // pilihan / simpan / batalkan sedang diproses
  const fileError = ref('') // kesalahan berkas yang dipilih atau diunggah
  const error = ref('') // kesalahan lain (muat baris, pilih, simpan)

  let rowsSeq = 0 // hanya respons permintaan terbaru yang dipakai

  const selectedTotal = computed(() =>
    batch.value ? batch.value.selected.new + batch.value.selected.changed : 0,
  )
  const isPreview = computed(() => batch.value?.status === 'preview')
  const isCommitted = computed(() => batch.value?.status === 'committed')
  const canCommit = computed(
    () => isPreview.value && !batch.value.expired && selectedTotal.value > 0 && !busy.value,
  )

  function reset() {
    batch.value = null
    rows.value = []
    meta.value = { page: 1, lastPage: 1, total: 0 }
    status.value = ''
    query.value = ''
    warningOnly.value = false
    fileError.value = ''
    error.value = ''
    rowsSeq++ // abaikan respons yang masih di jalan
    loadingRows.value = false
  }

  async function loadRows(page = meta.value.page) {
    if (!batch.value) return
    const seq = ++rowsSeq
    loadingRows.value = true
    try {
      const response = await getApi().listImportRows(batch.value.id, {
        status: status.value,
        q: query.value.trim(),
        warning: warningOnly.value ? 1 : '',
        page,
        per_page: perPage.value,
      })
      if (seq !== rowsSeq) return
      const last = response.meta.last_page
      if (page > last && last >= 1) {
        // Halaman yang diminta melewati akhir (mis. setelah filter berubah): ambil halaman terakhir.
        await loadRows(last)
        return
      }
      rows.value = response.data
      meta.value = { page: response.meta.current_page, lastPage: last, total: response.meta.total }
      error.value = ''
    } catch (e) {
      if (seq === rowsSeq) error.value = messageOf(e)
    } finally {
      if (seq === rowsSeq) loadingRows.value = false
    }
  }

  async function upload(file) {
    fileError.value = validateImportFile(file)
    if (fileError.value) return false

    uploading.value = true
    error.value = ''
    try {
      batch.value = await getApi().importSku(file)
    } catch (e) {
      fileError.value = e?.errors?.file?.[0] ?? messageOf(e)
      return false
    } finally {
      uploading.value = false
    }

    status.value = ''
    query.value = ''
    warningOnly.value = false
    meta.value = { page: 1, lastPage: 1, total: 0 }
    await loadRows(1)
    return true
  }

  async function setStatus(next) {
    status.value = next
    await loadRows(1)
  }

  async function setQuery(text) {
    query.value = text
    await loadRows(1)
  }

  async function setWarningOnly(flag) {
    warningOnly.value = Boolean(flag)
    await loadRows(1)
  }

  // Jumlah baris per halaman; hanya nilai dari PER_PAGE_OPTIONS. Kembali ke halaman 1.
  async function setPerPage(size) {
    const next = Number(size)
    if (!PER_PAGE_OPTIONS.includes(next) || next === perPage.value) return
    perPage.value = next
    await loadRows(1)
  }

  async function goTo(page) {
    const target = Math.min(Math.max(1, Number(page) || 1), meta.value.lastPage)
    await loadRows(target)
  }

  // Server yang menyimpan pilihan; `revert` mengembalikan tampilan bila permintaan gagal.
  async function applySelection(payload, revert) {
    busy.value = true
    error.value = ''
    try {
      batch.value = await getApi().selectImportRows(batch.value.id, payload)
      return true
    } catch (e) {
      revert?.()
      error.value = messageOf(e)
      return false
    } finally {
      busy.value = false
    }
  }

  async function toggle(row) {
    if (!isPreview.value || busy.value || !isSelectable(row)) return false
    const next = !row.selected
    row.selected = next // langsung terlihat; dikembalikan bila server menolak
    return applySelection({ selected: next, ids: [row.id] }, () => {
      row.selected = !next
    })
  }

  // statusKey: 'new' | 'changed' | 'all'
  async function selectStatus(statusKey, selected) {
    if (!isPreview.value || busy.value) return false
    const ok = await applySelection({ selected, status: statusKey })
    if (ok) await loadRows()
    return ok
  }

  async function refreshBatch() {
    try {
      batch.value = await getApi().getImport(batch.value.id)
    } catch {
      /* ringkasan lama tetap tampil */
    }
  }

  async function commit() {
    if (!canCommit.value) return false
    busy.value = true
    error.value = ''
    try {
      batch.value = await getApi().commitImport(batch.value.id)
      return true
    } catch (e) {
      error.value = messageOf(e)
      await refreshBatch() // keadaan di server mungkin berubah (kedaluwarsa, sudah disimpan, dsb.)
      return false
    } finally {
      busy.value = false
    }
  }

  async function discard() {
    if (!batch.value || busy.value) return false
    busy.value = true
    try {
      // Impor yang sudah disimpan tidak punya yang dibatalkan: cukup kembali ke awal.
      if (batch.value.status === 'preview') await getApi().discardImport(batch.value.id)
      reset()
      return true
    } catch (e) {
      error.value = messageOf(e)
      return false
    } finally {
      busy.value = false
    }
  }

  return {
    batch,
    rows,
    meta,
    status,
    query,
    warningOnly,
    perPage,
    uploading,
    loadingRows,
    busy,
    fileError,
    error,
    selectedTotal,
    isPreview,
    isCommitted,
    canCommit,
    upload,
    setStatus,
    setQuery,
    setWarningOnly,
    setPerPage,
    goTo,
    toggle,
    selectStatus,
    commit,
    discard,
    reset,
  }
}
