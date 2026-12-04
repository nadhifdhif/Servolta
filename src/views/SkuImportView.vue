<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { api, isMock } from '../api'
import Icon from '../components/Icon.vue'
import { useSkuImport } from '../composables/useSkuImport.js'
import { useToast } from '../composables/useToast.js'
import { downloadBlob } from '../lib/exportImage.js'
import {
  ACCEPT,
  MAX_FILE_MB,
  MAX_ROWS,
  PER_PAGE_OPTIONS,
  STATUS_LABELS,
  buildTemplateCsv,
  formatCount,
  isSelectable,
  pageWindow,
  statusTabs,
} from '../lib/skuImport.js'

const toast = useToast()

const {
  batch,
  rows,
  meta,
  status,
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
} = useSkuImport(() => api)

const file = ref(null)
const dragging = ref(false)
const inputEl = ref(null)
const confirming = ref(false)
const search = ref('')
let searchTimer = null

const tabs = computed(() => statusTabs(batch.value))
const pages = computed(() => pageWindow(meta.value.page, meta.value.lastPage))
const newCount = computed(() => batch.value?.counts.new ?? 0)
const changedCount = computed(() => batch.value?.counts.changed ?? 0)
const hasFilter = computed(
  () => status.value !== '' || search.value.trim() !== '' || warningOnly.value,
)

function pick(candidate) {
  file.value = candidate ?? null
  fileError.value = ''
}

function onDrop(event) {
  dragging.value = false
  pick(event.dataTransfer?.files?.[0])
}

async function submitFile() {
  if (!file.value || uploading.value) return
  if (await upload(file.value)) {
    file.value = null
    search.value = ''
    confirming.value = false
  }
}

function downloadTemplate() {
  downloadBlob(
    new Blob([buildTemplateCsv()], { type: 'text/csv;charset=utf-8' }),
    'contoh-impor-sku.csv',
  )
}

// Pencarian menunggu pengguna berhenti mengetik agar server tidak dipanggil di setiap huruf.
watch(search, (text) => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => setQuery(text), 300)
})
onBeforeUnmount(() => clearTimeout(searchTimer))

async function onCommit() {
  confirming.value = false
  const done = await commit()
  if (done) toast.show('SKU disimpan')
}

async function onDiscard() {
  confirming.value = false
  if (await discard()) {
    file.value = null
    search.value = ''
    toast.show('Impor dibatalkan')
  }
}

function startOver() {
  reset()
  file.value = null
  search.value = ''
  confirming.value = false
}
</script>

<template>
  <section class="search-page import-page">
    <header class="page-hero hero-with-action">
      <div>
        <h1>Impor SKU</h1>
        <p class="muted">
          Unggah daftar SKU dan nama produk dari Excel atau CSV. Periksa pratinjau dulu; tidak ada
          yang tersimpan sebelum Anda menekan Simpan.
        </p>
      </div>
      <RouterLink :to="{ name: 'sku-new' }" class="btn btn-ghost">Tambah satu SKU</RouterLink>
    </header>

    <p v-if="isMock" class="alert alert-warn" role="note">
      <Icon name="info" :size="16" /> Mode contoh hanya membaca berkas .csv. Untuk .xlsx, jalankan
      dengan backend asli.
    </p>

    <!-- 1. Unggah -->
    <form v-if="!batch" class="card import-upload" novalidate @submit.prevent="submitFile">
      <div
        :class="['dropzone', { over: dragging, bad: fileError }]"
        @dragover.prevent="dragging = true"
        @dragleave="dragging = false"
        @drop.prevent="onDrop"
      >
        <Icon name="upload" :size="26" />
        <b v-if="file">{{ file.name }}</b>
        <b v-else>Tarik berkas ke sini atau pilih dari komputer</b>
        <span class="small">
          .xlsx atau .csv · maks. {{ MAX_FILE_MB }} MB · maks. {{ formatCount(MAX_ROWS) }} baris
        </span>
        <button type="button" class="btn" @click="inputEl.click()">Pilih berkas</button>
        <input
          ref="inputEl"
          type="file"
          class="sr-only"
          :accept="ACCEPT"
          @change="pick($event.target.files[0])"
        />
      </div>
      <p v-if="fileError" class="field-error" role="alert">{{ fileError }}</p>

      <div class="import-hint">
        <p>
          <strong>Isi berkas:</strong> dua kolom berjudul <code>SKU</code> dan
          <code>Nama Produk</code> (kolom lain diabaikan). Baris pertama adalah judul.
        </p>
        <p class="muted small">
          Pastikan kolom SKU berformat teks agar nol di depan tidak hilang. Baris yang disembunyikan
          oleh filter Excel tetap ikut terbaca.
          <button type="button" class="link-btn" @click="downloadTemplate">
            Unduh contoh berkas (CSV)
          </button>
        </p>
      </div>

      <div class="actions">
        <button type="submit" class="btn btn-primary" :disabled="!file || uploading">
          <Icon name="upload" :size="16" />
          {{ uploading ? 'Memeriksa berkas...' : 'Periksa berkas' }}
        </button>
      </div>
    </form>

    <!-- 3. Selesai -->
    <div v-else-if="isCommitted" class="card done" role="status">
      <p class="notice-title"><Icon name="check" :size="18" /> Impor selesai</p>
      <dl class="import-result">
        <div>
          <dt>SKU baru</dt>
          <dd>{{ formatCount(batch.result?.created) }}</dd>
        </div>
        <div>
          <dt>Nama diperbarui</dt>
          <dd>{{ formatCount(batch.result?.updated) }}</dd>
        </div>
        <div>
          <dt>Dilewati</dt>
          <dd>{{ formatCount(batch.result?.skipped) }}</dd>
        </div>
      </dl>
      <p v-if="batch.result?.skipped" class="muted small">
        Baris dilewati bila datanya sudah berubah sejak pratinjau (mis. SKU itu baru dibuat orang
        lain), supaya tidak menimpa pekerjaan mereka.
      </p>
      <p class="muted small">Berkas: {{ batch.filename }}</p>
      <div class="actions">
        <RouterLink :to="{ name: 'faq' }" class="btn btn-primary">Buka FAQ</RouterLink>
        <button type="button" class="btn" @click="startOver">Impor berkas lain</button>
      </div>
    </div>

    <!-- 2. Pratinjau -->
    <template v-else>
      <div class="card import-summary">
        <div class="card-head">
          <h2 class="import-file"><Icon name="file" :size="16" /> {{ batch.filename }}</h2>
          <button type="button" class="btn btn-ghost" :disabled="busy" @click="onDiscard">
            Batalkan impor
          </button>
        </div>

        <p v-if="batch.expired" class="alert alert-warn" role="alert">
          <Icon name="info" :size="16" /> Pratinjau ini sudah kedaluwarsa. Batalkan, lalu unggah
          ulang berkasnya.
        </p>
        <p v-if="error" class="alert alert-error" role="alert">
          <Icon name="info" :size="16" /> {{ error }}
        </p>

        <div class="tabs" role="tablist" aria-label="Saring menurut status">
          <button
            v-for="tab in tabs"
            :key="tab.key || 'all'"
            type="button"
            role="tab"
            :aria-selected="status === tab.key"
            :class="['tab', { active: status === tab.key }]"
            @click="setStatus(tab.key)"
          >
            {{ tab.label }} <span class="count">{{ formatCount(tab.count) }}</span>
          </button>
        </div>

        <div class="toolbar import-toolbar">
          <div class="search-field">
            <Icon name="search" :size="16" />
            <input
              v-model="search"
              class="input"
              type="search"
              placeholder="Cari SKU atau nama..."
              aria-label="Cari di dalam pratinjau"
            />
          </div>
          <label v-if="batch.warnings" class="check">
            <input
              type="checkbox"
              :checked="warningOnly"
              @change="setWarningOnly($event.target.checked)"
            />
            Hanya yang berperingatan ({{ formatCount(batch.warnings) }})
          </label>
          <label class="per-page">
            Tampilkan
            <select
              class="input"
              :value="perPage"
              aria-label="Jumlah baris per halaman"
              @change="setPerPage($event.target.value)"
            >
              <option v-for="size in PER_PAGE_OPTIONS" :key="size" :value="size">{{ size }}</option>
            </select>
            baris
          </label>
        </div>

        <div v-if="isPreview" class="actions import-bulk">
          <button
            type="button"
            class="btn"
            :disabled="busy || !newCount"
            @click="selectStatus('new', true)"
          >
            Pilih semua yang baru ({{ formatCount(newCount) }})
          </button>
          <button
            v-if="changedCount"
            type="button"
            class="btn"
            :disabled="busy"
            @click="selectStatus('changed', true)"
          >
            Pilih semua yang berubah ({{ formatCount(changedCount) }})
          </button>
          <button
            type="button"
            class="btn btn-ghost"
            :disabled="busy || !selectedTotal"
            @click="selectStatus('all', false)"
          >
            Kosongkan pilihan
          </button>
        </div>
      </div>

      <div v-if="loadingRows && !rows.length" class="card skeleton" aria-busy="true"></div>

      <div v-else-if="!rows.length" class="empty-state">
        <p>
          <strong>{{
            hasFilter ? 'Tidak ada baris yang cocok dengan saringan' : 'Tidak ada baris'
          }}</strong>
        </p>
      </div>

      <div v-else :class="['card', 'table-card', { loading: loadingRows }]">
        <div class="table-wrap">
          <table class="import-table">
            <thead>
              <tr>
                <th scope="col" class="col-check"><span class="sr-only">Dipilih</span></th>
                <th scope="col" class="col-line">Baris</th>
                <th scope="col">SKU</th>
                <th scope="col">Nama produk</th>
                <th scope="col">Status</th>
                <th scope="col">Keterangan</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in rows" :key="row.id" :class="['import-row', `row-${row.status}`]">
                <td class="col-check">
                  <input
                    type="checkbox"
                    :checked="row.selected"
                    :disabled="!isPreview || busy || !isSelectable(row)"
                    :aria-label="`Pilih baris ${row.line}`"
                    @change="toggle(row)"
                  />
                </td>
                <td class="col-line">{{ row.line }}</td>
                <td>
                  <span class="sku-chip">{{ row.sku }}</span>
                </td>
                <td>
                  <template v-if="row.status === 'changed'">
                    <span class="name-old">Tersimpan: {{ row.existing_name }}</span>
                    <span class="name-new">Berkas: {{ row.name }}</span>
                  </template>
                  <template v-else>{{ row.name }}</template>
                </td>
                <td>
                  <span :class="['badge', `status-${row.status}`]">{{
                    STATUS_LABELS[row.status]
                  }}</span>
                </td>
                <td class="col-note">
                  <span v-if="row.message && row.status !== 'changed'">{{ row.message }}</span>
                  <span v-if="row.warning" class="warn-text">
                    <Icon name="info" :size="14" /> {{ row.warning }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <nav v-if="meta.lastPage > 1" class="pager" aria-label="Halaman pratinjau">
          <button
            type="button"
            class="btn btn-ghost"
            :disabled="meta.page <= 1 || loadingRows"
            @click="goTo(meta.page - 1)"
          >
            Sebelumnya
          </button>
          <template v-for="(item, index) in pages" :key="`${item}-${index}`">
            <span v-if="item === '…'" class="pager-gap" aria-hidden="true">…</span>
            <button
              v-else
              type="button"
              :class="['btn', item === meta.page ? 'btn-primary' : 'btn-ghost']"
              :aria-current="item === meta.page ? 'page' : undefined"
              :disabled="loadingRows"
              @click="goTo(item)"
            >
              {{ item }}
            </button>
          </template>
          <button
            type="button"
            class="btn btn-ghost"
            :disabled="meta.page >= meta.lastPage || loadingRows"
            @click="goTo(meta.page + 1)"
          >
            Berikutnya
          </button>
        </nav>
        <p class="muted small import-count">
          {{ formatCount(meta.total) }} baris{{ hasFilter ? ' sesuai saringan' : '' }}
        </p>
      </div>

      <!-- Simpan -->
      <div v-if="isPreview" class="card import-commit">
        <p class="import-commit-text">
          <strong>{{ formatCount(selectedTotal) }}</strong> baris dipilih
          <span class="muted">
            ({{ formatCount(batch.selected.new) }} SKU baru,
            {{ formatCount(batch.selected.changed) }} nama diperbarui)
          </span>
        </p>

        <div
          v-if="confirming"
          class="import-confirm"
          role="alertdialog"
          aria-label="Konfirmasi simpan"
        >
          <p>
            Simpan {{ formatCount(batch.selected.new) }} SKU baru dan perbarui
            {{ formatCount(batch.selected.changed) }} nama produk? Ini mengubah data produk.
          </p>
          <div class="actions">
            <button type="button" class="btn btn-primary" :disabled="busy" @click="onCommit">
              {{ busy ? 'Menyimpan...' : 'Ya, simpan' }}
            </button>
            <button
              type="button"
              class="btn btn-ghost"
              :disabled="busy"
              @click="confirming = false"
            >
              Kembali
            </button>
          </div>
        </div>
        <div v-else class="actions">
          <button
            type="button"
            class="btn btn-primary"
            :disabled="!canCommit"
            @click="confirming = true"
          >
            Simpan {{ formatCount(selectedTotal) }} baris
          </button>
        </div>
      </div>
    </template>
  </section>
</template>
