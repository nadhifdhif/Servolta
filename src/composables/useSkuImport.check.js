import assert from 'node:assert/strict'
import { test } from 'node:test'

// Node tidak punya localStorage: sediakan penyimpanan sederhana sebelum modul mock dimuat.
const store = new Map()
globalThis.localStorage = {
  getItem: (key) => (store.has(key) ? store.get(key) : null),
  setItem: (key, value) => store.set(key, String(value)),
  removeItem: (key) => store.delete(key),
}

const mock = await import('../api/mock.js')
const { ApiError } = await import('../api/errors.js')
const { tokenStorage } = await import('../api/token.js')
const { useSkuImport } = await import('./useSkuImport.js')
mock.setMockDelay(0)

async function loginAs(code) {
  tokenStorage.set((await mock.login(code, 'password')).token)
}

const csv = (text, name = 'master.csv') => new File([text], name, { type: 'text/csv' })

// Satu baris sama, satu berubah, dua baru, dua bermasalah, satu duplikat (sama dengan tes lain).
async function sample() {
  const [a, b] = await mock.listProducts()
  return csv(
    [
      'SKU;Nama Produk',
      `${a.sku};${a.name}`,
      `${b.sku};Nama baru dari berkas`,
      'IMP-0001;Produk impor satu',
      'IMP-0002;Produk impor dua',
      'BAD SKU;SKU ada spasi',
      'IMP-0005;',
      'imp-0001;Produk impor satu',
    ].join('\n'),
  )
}

async function fresh(getApi = () => mock) {
  mock.resetMock()
  await loginAs('STAFF01')
  return useSkuImport(getApi)
}

// Klien API yang sebagian fungsinya diganti (untuk meniru galat atau respons yang lambat).
const withApi = (overrides) => () => ({ ...mock, ...overrides })

test('unggah: pratinjau dimuat, keadaan awal benar', async () => {
  const imp = await fresh()

  assert.equal(await imp.upload(await sample()), true)

  assert.equal(imp.batch.value.status, 'preview')
  assert.deepEqual(imp.batch.value.counts, { new: 2, same: 2, changed: 1, problem: 2 })
  assert.equal(imp.rows.value.length, 7)
  assert.deepEqual(imp.meta.value, { page: 1, lastPage: 1, total: 7 })
  assert.equal(imp.selectedTotal.value, 2)
  assert.equal(imp.isPreview.value, true)
  assert.equal(imp.isCommitted.value, false)
  assert.equal(imp.canCommit.value, true)
  assert.equal(imp.fileError.value, '')
  assert.equal(imp.uploading.value, false)
  assert.equal(imp.loadingRows.value, false)
})

test('unggah: berkas tidak layak ditolak di sisi klien tanpa memanggil server', async () => {
  let calls = 0
  const imp = await fresh(withApi({ importSku: async () => (calls++, {}) }))

  assert.equal(await imp.upload(csv('x', 'daftar.pdf')), false)
  assert.equal(imp.fileError.value, 'Format berkas harus .xlsx atau .csv.')
  assert.equal(await imp.upload(null), false)
  assert.match(imp.fileError.value, /Pilih berkas/)
  assert.equal(calls, 0)
  assert.equal(imp.batch.value, null)
})

test('unggah: kesalahan dari server ditampilkan pada berkas dan tidak ada pratinjau', async () => {
  const imp = await fresh()

  assert.equal(await imp.upload(csv('Barang;Harga\nA;1\n')), false)
  assert.match(imp.fileError.value, /Kolom SKU dan Nama Produk tidak ditemukan/)
  assert.equal(imp.batch.value, null)
  assert.equal(imp.uploading.value, false)

  // Berhasil sesudahnya: kesalahan lama hilang.
  assert.equal(await imp.upload(await sample()), true)
  assert.equal(imp.fileError.value, '')
})

test('saringan status, pencarian, dan peringatan mengembalikan ke halaman 1', async () => {
  const imp = await fresh()
  const lines = ['SKU,Nama Produk']
  for (let i = 1; i <= 120; i++) lines.push(`P-${String(i).padStart(3, '0')},Produk ${i}`)
  lines.push('BRD-001,Papan mirip')
  await imp.upload(csv(lines.join('\n')))
  assert.equal(imp.meta.value.lastPage, 3)
  assert.equal(imp.rows.value.length, 50)

  await imp.goTo(3)
  assert.equal(imp.meta.value.page, 3)
  assert.equal(imp.rows.value.length, 21)
  await imp.goTo(99) // dibatasi ke halaman terakhir
  assert.equal(imp.meta.value.page, 3)
  await imp.goTo(-4)
  assert.equal(imp.meta.value.page, 1)

  await imp.goTo(2)
  await imp.setQuery('p-050')
  assert.equal(imp.meta.value.page, 1)
  assert.deepEqual(
    imp.rows.value.map((r) => r.sku),
    ['P-050'],
  )
  await imp.setQuery('')

  await imp.setStatus('problem')
  assert.equal(imp.rows.value.length, 0)
  await imp.setStatus('')
  assert.equal(imp.meta.value.total, 121)

  await imp.setWarningOnly(false)
  assert.equal(imp.warningOnly.value, false)
})

test('centang satu baris: tersimpan di server dan hitungan ikut berubah', async () => {
  const imp = await fresh()
  await imp.upload(await sample())
  const row = imp.rows.value.find((r) => r.line === 4)
  assert.equal(row.selected, true)

  assert.equal(await imp.toggle(row), true)
  assert.equal(row.selected, false)
  assert.deepEqual(imp.batch.value.selected, { new: 1, changed: 0 })
  assert.equal(imp.selectedTotal.value, 1)

  assert.equal(await imp.toggle(row), true)
  assert.equal(row.selected, true)
  assert.equal(imp.selectedTotal.value, 2)
  assert.equal(imp.busy.value, false)
})

test('baris sama dan bermasalah tidak bisa dicentang', async () => {
  const imp = await fresh()
  await imp.upload(await sample())

  for (const line of [2, 6, 7, 8]) {
    const row = imp.rows.value.find((r) => r.line === line)
    assert.equal(await imp.toggle(row), false, `baris ${line}`)
    assert.equal(row.selected, false)
  }
  assert.equal(imp.selectedTotal.value, 2)
})

test('centang yang ditolak server dikembalikan dan pesan ditampilkan', async () => {
  const imp = await fresh(
    withApi({
      selectImportRows: async () => {
        throw new ApiError('Impor ini sudah disimpan.', 409)
      },
    }),
  )
  await imp.upload(await sample())
  const row = imp.rows.value.find((r) => r.line === 4)

  assert.equal(await imp.toggle(row), false)
  assert.equal(row.selected, true, 'dikembalikan ke keadaan semula')
  assert.equal(imp.error.value, 'Impor ini sudah disimpan.')
  assert.equal(imp.busy.value, false)
})

test('pilih / kosongkan semua per status memuat ulang baris', async () => {
  const imp = await fresh()
  await imp.upload(await sample())

  assert.equal(await imp.selectStatus('all', false), true)
  assert.equal(imp.selectedTotal.value, 0)
  assert.equal(imp.canCommit.value, false)
  assert.ok(imp.rows.value.every((r) => r.selected === false))

  await imp.selectStatus('changed', true)
  assert.deepEqual(imp.batch.value.selected, { new: 0, changed: 1 })
  assert.equal(imp.rows.value.find((r) => r.line === 3).selected, true)

  await imp.selectStatus('new', true)
  assert.equal(imp.selectedTotal.value, 3)
})

test('simpan: produk tertulis dan keadaan menjadi selesai', async () => {
  const imp = await fresh()
  await imp.upload(await sample())
  const before = (await mock.listProducts()).length

  assert.equal(await imp.commit(), true)

  assert.equal(imp.isCommitted.value, true)
  assert.equal(imp.isPreview.value, false)
  assert.deepEqual(imp.batch.value.result, { created: 2, updated: 0, skipped: 0 })
  assert.equal((await mock.listProducts()).length, before + 2)
  assert.equal(imp.busy.value, false)
  assert.equal(await imp.commit(), false, 'tidak bisa dua kali')
})

test('simpan tanpa pilihan tidak memanggil server', async () => {
  let calls = 0
  const imp = await fresh(withApi({ commitImport: async () => (calls++, {}) }))
  await imp.upload(await sample())
  await imp.selectStatus('all', false)

  assert.equal(await imp.commit(), false)
  assert.equal(calls, 0)
})

test('simpan gagal: pesan tampil dan ringkasan disegarkan dari server', async () => {
  let refreshed = 0
  const imp = await fresh(
    withApi({
      commitImport: async () => {
        throw new ApiError(
          'Pratinjau sudah kedaluwarsa (lebih dari 24 jam). Unggah ulang berkasnya.',
          409,
        )
      },
      getImport: async (id) => {
        refreshed++
        return { ...(await mock.getImport(id)), expired: true }
      },
    }),
  )
  await imp.upload(await sample())

  assert.equal(await imp.commit(), false)
  assert.match(imp.error.value, /kedaluwarsa/)
  assert.equal(refreshed, 1)
  assert.equal(imp.batch.value.expired, true)
  assert.equal(imp.canCommit.value, false, 'pratinjau kedaluwarsa tidak bisa disimpan')
  assert.equal(imp.busy.value, false)
})

test('batalkan: pratinjau dibuang di server dan keadaan kembali ke awal', async () => {
  const imp = await fresh()
  await imp.upload(await sample())
  const id = imp.batch.value.id
  await imp.setStatus('new')

  assert.equal(await imp.discard(), true)

  assert.equal(imp.batch.value, null)
  assert.deepEqual(imp.rows.value, [])
  assert.equal(imp.status.value, '')
  assert.equal(imp.error.value, '')
  assert.equal((await mock.getImport(id)).status, 'discarded')
})

test('"impor berkas lain" sesudah simpan tidak memanggil server', async () => {
  let discards = 0
  const imp = await fresh(withApi({ discardImport: async () => (discards++, null) }))
  await imp.upload(await sample())
  await imp.commit()

  assert.equal(await imp.discard(), true)
  assert.equal(discards, 0)
  assert.equal(imp.batch.value, null)
})

test('respons lama yang datang terlambat tidak menimpa yang baru', async () => {
  const delays = new Map([
    ['new', 40],
    ['problem', 1],
  ])
  const imp = await fresh(
    withApi({
      listImportRows: async (id, params) => {
        await new Promise((resolve) => setTimeout(resolve, delays.get(params.status) ?? 0))
        return mock.listImportRows(id, params)
      },
    }),
  )
  await imp.upload(await sample())

  const slow = imp.setStatus('new') // lambat
  const fast = imp.setStatus('problem') // cepat, diminta belakangan
  await Promise.all([slow, fast])

  assert.equal(imp.status.value, 'problem')
  assert.ok(imp.rows.value.length > 0 && imp.rows.value.every((r) => r.status === 'problem'))
  assert.equal(imp.loadingRows.value, false)
})

test('halaman yang melewati akhir: composable meminta halaman terakhir', async () => {
  const requested = []
  const imp = await fresh(
    withApi({
      listImportRows: async (id, params) => {
        requested.push(params.page)
        const real = await mock.listImportRows(id, params)
        // Meniru server yang total halamannya menyusut: halaman 3 kini tidak ada (hanya 2).
        return params.page === 3
          ? { data: [], meta: { ...real.meta, current_page: 3, last_page: 2 } }
          : real
      },
    }),
  )
  const lines = [
    'SKU,Nama Produk',
    ...Array.from({ length: 130 }, (_, i) => `S-${i + 1},P ${i + 1}`),
  ]
  await imp.upload(csv(lines.join('\n')))
  assert.equal(imp.meta.value.lastPage, 3)
  requested.length = 0

  await imp.goTo(3)

  assert.deepEqual(requested, [3, 2])
  assert.equal(imp.meta.value.page, 2)
  assert.equal(imp.loadingRows.value, false)
})

test('kesalahan memuat baris ditampilkan dan tidak menghapus baris lama', async () => {
  let fail = false
  const imp = await fresh(
    withApi({
      listImportRows: async (id, params) => {
        if (fail)
          throw new ApiError('Tidak dapat terhubung ke server. Pastikan backend berjalan.', 0)
        return mock.listImportRows(id, params)
      },
    }),
  )
  await imp.upload(await sample())
  fail = true

  await imp.setStatus('new')

  assert.equal(imp.error.value, 'Tidak dapat terhubung ke server. Pastikan backend berjalan.')
  assert.equal(imp.rows.value.length, 7, 'baris lama tetap tampil')
  assert.equal(imp.loadingRows.value, false)
})

test('reset membersihkan semuanya', async () => {
  const imp = await fresh()
  await imp.upload(await sample())
  await imp.setQuery('imp')

  imp.reset()

  assert.equal(imp.batch.value, null)
  assert.deepEqual(imp.rows.value, [])
  assert.equal(imp.query.value, '')
  assert.equal(imp.canCommit.value, false)
  assert.deepEqual(imp.meta.value, { page: 1, lastPage: 1, total: 0 })
})

test('baris per halaman: pilihan 10 sampai 200, kembali ke halaman 1, dan nilai lain ditolak', async () => {
  const requested = []
  const imp = await fresh(
    withApi({
      listImportRows: async (id, params) => {
        requested.push(params.per_page)
        return mock.listImportRows(id, params)
      },
    }),
  )
  const lines = [
    'SKU,Nama Produk',
    ...Array.from({ length: 260 }, (_, i) => `S-${i + 1},P ${i + 1}`),
  ]
  await imp.upload(csv(lines.join('\n')))
  assert.equal(imp.perPage.value, 50)
  assert.equal(imp.rows.value.length, 50)
  assert.equal(imp.meta.value.lastPage, 6)

  await imp.goTo(3)
  assert.equal(imp.meta.value.page, 3)

  await imp.setPerPage(200)
  assert.equal(imp.perPage.value, 200)
  assert.equal(imp.rows.value.length, 200)
  assert.deepEqual(imp.meta.value, { page: 1, lastPage: 2, total: 260 })

  await imp.setPerPage('25') // dari <select>: berupa teks
  assert.equal(imp.perPage.value, 25)
  assert.equal(imp.rows.value.length, 25)
  assert.equal(imp.meta.value.lastPage, 11)

  const calls = requested.length
  for (const bad of [5, 7, 201, 1000, 'abc', null, undefined, 25]) await imp.setPerPage(bad)
  assert.equal(imp.perPage.value, 25)
  assert.equal(requested.length, calls, 'nilai tidak sah atau sama tidak memanggil server')

  // Pilihan tetap dipakai saat berkas lain diunggah.
  imp.reset()
  await imp.upload(csv(lines.join('\n')))
  assert.equal(imp.rows.value.length, 25)
  assert.equal(requested.at(-1), 25)
})
