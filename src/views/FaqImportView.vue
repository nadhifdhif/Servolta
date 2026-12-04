<script setup>
import { computed, ref } from 'vue'
import { api, isMock } from '../api'
import Icon from '../components/Icon.vue'
import { useFaqImport } from '../composables/useFaqImport.js'
import { useToast } from '../composables/useToast.js'
import { downloadBlob } from '../lib/exportImage.js'
import { buildFaqTemplateCsv, truncateText } from '../lib/faqImport.js'
import {
  ACCEPT,
  MAX_FILE_MB,
  MAX_ROWS,
  PER_PAGE_OPTIONS,
  STATUS_LABELS,
  formatCount,
  isSelectable,
  pageWindow,
  statusTabs,
} from '../lib/skuImport.js'

const toast = useToast()

const {
  preview,
  selected,
  result,
  status,
  warningOnly,
  perPage,
  uploading,
  busy,
  fileError,
  error,
  counts,
  warnings,
  ignoredColumns,
  pageRows,
  meta,
  filtered,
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
} = useFaqImport(() => api)

const file = ref(null)
const dragging = ref(false)
const inputEl = ref(null)
const confirming = ref(false)
const search = ref('')
const expanded = ref(new Set())

const TEXT_LIMIT = 200

const tabs = computed(() =>
  statusTabs({ total_rows: preview.value?.total_rows ?? 0, counts: counts.value }),
)
const pages = computed(() => pageWindow(meta.value.page, meta.value.lastPage))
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
  if (await analyze(file.value)) {
    search.value = ''
    expanded.value = new Set()
    confirming.value = false
  }
}

function downloadTemplate() {
  downloadBlob(
    new Blob([buildFaqTemplateCsv()], { type: 'text/csv;charset=utf-8' }),
    'contoh-impor-faq.csv',
  )
}

// Pencarian dikerjakan di browser, jadi langsung tanpa menunggu.
function onSearch(text) {
  search.value = text
  setQuery(text)
}

function toggleExpand(line) {
  const next = new Set(expanded.value)
  if (next.has(line)) next.delete(line)
  else next.add(line)
  expanded.value = next
}

const isLong = (row) =>
  truncateText(row.answer, TEXT_LIMIT).truncated ||
  truncateText(row.existing_answer, TEXT_LIMIT).truncated

const shown = (text, line) =>
  expanded.value.has(line) ? text : truncateText(text, TEXT_LIMIT).text

async function onCommit() {
  confirming.value = false
  if (await commit()) toast.show('FAQ disimpan')
}

function startOver() {
  reset()
  file.value = null
  search.value = ''
  expanded.value = new Set()
  confirming.value = false
}
</script>

<template>
  <section class="search-page import-page">
    <header class="page-hero hero-with-action">
      <div>
        <h1>Impor FAQ</h1>
        <p class="muted">
          Unggah FAQ dari Excel atau CSV. Periksa pratinjau dulu; tidak ada yang tersimpan sebelum
          Anda menekan Simpan, dan tidak ada yang disimpan di server selama Anda memeriksa.
        </p>
      </div>
      <RouterLink :to="{ name: 'faq-new' }" class="btn btn-ghost">Tambah satu FAQ</RouterLink>
    </header>

    <p v-if="isMock" class="alert alert-warn" role="note">
      <Icon name="info" :size="16" /> Mode contoh hanya membaca berkas .csv. Untuk .xlsx, jalankan
      dengan backend asli.
    </p>

    <!-- 1. Unggah -->
    <form v-if="!preview" class="card import-upload" novalidate @submit.prevent="submitFile">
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
          <strong>Isi berkas:</strong> kolom <code>SKU</code>, <code>QUESTION</code> (pertanyaan),
          dan <code>ANSWER</code> (jawaban). Satu baris satu FAQ; baris pertama adalah judul.
        </p>
        <p class="muted small">
          Produknya harus sudah terdaftar (lewat Impor SKU atau Tambah SKU). Kolom lain, termasuk
          NAME, CROSS, dan UP, diabaikan. Jawaban boleh berbaris-baris dalam satu sel.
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
    <div v-else-if="isDone" class="card done" role="status">
      <p class="notice-title"><Icon name="check" :size="18" /> Impor selesai</p>
      <dl class="import-result">
        <div>
          <dt>FAQ baru</dt>
          <dd>{{ formatCount(result.created) }}</dd>
        </div>
        <div>
          <dt>Jawaban diperbarui</dt>
          <dd>{{ formatCount(result.updated) }}</dd>
        </div>
        <div>
          <dt>Dilewati</dt>
          <dd>{{ formatCount(result.skipped) }}</dd>
        </div>
      </dl>
      <p v-if="result.skipped" class="muted small">
        Baris dilewati bila datanya sudah berubah sejak pratinjau (mis. FAQ itu baru dibuat atau
        diperbarui orang lain), supaya tidak menimpa pekerjaan mereka. Unggah berkasnya lagi untuk
        melihat keadaan terbaru.
      </p>
      <p class="muted small">Berkas: {{ preview.filename }}</p>
      <div class="actions">
        <RouterLink :to="{ name: 'faq' }" class="btn btn-primary">Buka FAQ</RouterLink>
        <button type="button" class="btn" @click="startOver">Impor berkas lain</button>
      </div>
    </div>

    <!-- 2. Pratinjau -->
    <template v-else>
      <div class="card import-summary">
        <div class="card-head">
          <h2 class="import-file"><Icon name="file" :size="16" /> {{ preview.filename }}</h2>
          <button type="button" class="btn btn-ghost" :disabled="busy" @click="startOver">
            Batalkan impor
          </button>
        </div>

        <p v-if="ignoredColumns.length" class="muted small import-ignored">
          Kolom yang tidak diimpor: {{ ignoredColumns.join(', ') }}.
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
              :value="search"
              class="input"
              type="search"
              placeholder="Cari di pratinjau..."
              aria-label="Cari di dalam pratinjau"
              @input="onSearch($event.target.value)"
            />
          </div>
          <label v-if="warnings" class="check">
            <input
              type="checkbox"
              :checked="warningOnly"
              @change="setWarningOnly($event.target.checked)"
            />
            Hanya yang berperingatan ({{ formatCount(warnings) }})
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

        <div class="actions import-bulk">
          <button
            type="button"
            class="btn"
            :disabled="busy || !counts.new"
            @click="selectStatus('new', true)"
          >
            Pilih semua yang baru ({{ formatCount(counts.new) }})
          </button>
          <button
            v-if="counts.changed"
            type="button"
            class="btn"
            :disabled="busy"
            @click="selectStatus('changed', true)"
          >
            Pilih semua yang berubah ({{ formatCount(counts.changed) }})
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

      <div v-if="!pageRows.length" class="empty-state">
        <p>
          <strong>{{
            hasFilter ? 'Tidak ada baris yang cocok dengan saringan' : 'Tidak ada baris'
          }}</strong>
        </p>
      </div>

      <div v-else class="card table-card">
        <div class="table-wrap">
          <table class="import-table faq-import-table">
            <thead>
              <tr>
                <th scope="col" class="col-check"><span class="sr-only">Dipilih</span></th>
                <th scope="col" class="col-line">Baris</th>
                <th scope="col">SKU</th>
                <th scope="col">Pertanyaan dan jawaban</th>
                <th scope="col">Status</th>
                <th scope="col">Keterangan</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in pageRows"
                :key="row.line"
                :class="['import-row', `row-${row.status}`]"
              >
                <td class="col-check">
                  <input
                    type="checkbox"
                    :checked="selected.has(row.line)"
                    :disabled="busy || !isSelectable(row)"
                    :aria-label="`Pilih baris ${row.line}`"
                    @change="toggle(row)"
                  />
                </td>
                <td class="col-line">{{ row.line }}</td>
                <td>
                  <span class="sku-chip">{{ row.sku }}</span>
                  <span v-if="row.product_name" class="product-name">{{ row.product_name }}</span>
                </td>
                <td class="col-qa">
                  <strong class="qa-question">{{ row.question }}</strong>
                  <template v-if="row.status === 'changed'">
                    <span class="name-old qa-text">
                      Tersimpan: {{ shown(row.existing_answer, row.line) }}
                    </span>
                    <span class="name-new qa-text">
                      Berkas: {{ shown(row.answer, row.line) }}
                    </span>
                  </template>
                  <span v-else class="qa-answer qa-text">{{ shown(row.answer, row.line) }}</span>
                  <button
                    v-if="isLong(row)"
                    type="button"
                    class="link-btn"
                    @click="toggleExpand(row.line)"
                  >
                    {{ expanded.has(row.line) ? 'Ringkas' : 'Selengkapnya' }}
                  </button>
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
            :disabled="meta.page <= 1"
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
              @click="goTo(item)"
            >
              {{ item }}
            </button>
          </template>
          <button
            type="button"
            class="btn btn-ghost"
            :disabled="meta.page >= meta.lastPage"
            @click="goTo(meta.page + 1)"
          >
            Berikutnya
          </button>
        </nav>
        <p class="muted small import-count">
          {{ formatCount(filtered.length) }} baris{{ hasFilter ? ' sesuai saringan' : '' }}
        </p>
      </div>

      <!-- Simpan -->
      <div v-if="isPreview" class="card import-commit">
        <p class="import-commit-text">
          <strong>{{ formatCount(selectedTotal) }}</strong> baris dipilih
          <span class="muted">
            ({{ formatCount(selectedCounts.new) }} FAQ baru,
            {{ formatCount(selectedCounts.changed) }} jawaban diperbarui)
          </span>
        </p>

        <div
          v-if="confirming"
          class="import-confirm"
          role="alertdialog"
          aria-label="Konfirmasi simpan"
        >
          <p>
            Simpan {{ formatCount(selectedCounts.new) }} FAQ baru dan perbarui
            {{ formatCount(selectedCounts.changed) }} jawaban? Ini mengubah data FAQ.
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
