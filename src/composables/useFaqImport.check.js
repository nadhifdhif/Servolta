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
const { useFaqImport } = await import('./useFaqImport.js')
mock.setMockDelay(0)

async function loginAs(code) {
  tokenStorage.set((await mock.login(code, 'password')).token)
}

const csv = (text, name = 'faq.csv') => new File([text], name, { type: 'text/csv' })

// Satu baris sama, dua baru, dua bermasalah, dua konflik (7 baris data).
async function sample() {
  const [a, b] = await mock.listProducts()
  const [first] = await mock.listFaqs(a.id)
  return csv(
    [
      'SKU;QUESTION;ANSWER',
      `${a.sku};${first.question};${first.answer}`,
      `${a.sku};Pertanyaan baru A?;Jawaban baru A.`,
      `${b.sku};Pertanyaan baru B?;Jawaban baru B.`,
      'XXX-9;Q?;A.',
      `${a.sku};Kosong?;`,
      `${b.sku};Dobel?;Satu.`,
      `${b.sku};Dobel?;Dua.`,
    ].join('\n'),
  )
}

async function fresh(getApi = () => mock) {
  mock.resetMock()
  await loginAs('STAFF01')
  return useFaqImport(getApi)
}

// Klien API yang sebagian fungsinya diganti (untuk meniru galat, menghitung panggilan, atau respons lambat).
const withApi = (overrides) => () => ({ ...mock, ...overrides })

test('unggah: pratinjau dimuat dan baris baru dipilih otomatis', async () => {
  const imp = await fresh()

  assert.equal(await imp.analyze(await sample()), true)

  assert.equal(imp.isPreview.value, true)
  assert.equal(imp.isDone.value, false)
  assert.deepEqual(imp.counts.value, { new: 2, same: 1, changed: 0, problem: 4 })
  assert.equal(imp.rows.value.length, 7)
  assert.equal(imp.pageRows.value.length, 7)
  assert.deepEqual(imp.meta.value, { page: 1, lastPage: 1, total: 7 })
  assert.deepEqual([...imp.selected.value].sort(), [3, 4])
  assert.deepEqual(imp.selectedCounts.value, { new: 2, changed: 0 })
  assert.equal(imp.selectedTotal.value, 2)
  assert.equal(imp.canCommit.value, true)
  assert.equal(imp.fileError.value, '')
  assert.equal(imp.uploading.value, false)
  assert.equal(imp.warnings.value, 0)
})

test('unggah: berkas tidak layak ditolak di klien tanpa memanggil server', async () => {
  let calls = 0
  const imp = await fresh(withApi({ previewFaqImport: async () => (calls++, {}) }))

  assert.equal(await imp.analyze(csv('x', 'faq.pdf')), false)
  assert.equal(imp.fileError.value, 'Format berkas harus .xlsx atau .csv.')
  assert.equal(await imp.analyze(null), false)
  assert.equal(calls, 0)
  assert.equal(imp.preview.value, null)
})

test('unggah: kesalahan server ditampilkan pada berkas dan tidak ada pratinjau', async () => {
  const imp = await fresh()

  assert.equal(await imp.analyze(csv('SKU;QUESTION\nA;B\n')), false)
  assert.match(imp.fileError.value, /"Jawaban" \(ANSWER\) tidak ditemukan/)
  assert.equal(imp.preview.value, null)
  assert.equal(imp.uploading.value, false)

  assert.equal(await imp.analyze(await sample()), true)
  assert.equal(imp.fileError.value, '')
})

test('saring, cari, dan halaman dikerjakan di browser tanpa memanggil server', async () => {
  const calls = { preview: 0, commit: 0 }
  const imp = await fresh(
    withApi({
      previewFaqImport: async (f) => (calls.preview++, mock.previewFaqImport(f)),
      commitFaqImport: async (...args) => (calls.commit++, mock.commitFaqImport(...args)),
    }),
  )
  const [a] = await mock.listProducts()
  const lines = ['SKU,QUESTION,ANSWER']
  for (let i = 1; i <= 120; i++) lines.push(`${a.sku},Pertanyaan ${i}?,Jawaban ${i}.`)
  lines.push('XXX-1,Q?,A.')
  await imp.analyze(csv(lines.join('\n')))
  assert.equal(calls.preview, 1)
  assert.deepEqual(imp.meta.value, { page: 1, lastPage: 3, total: 121 })
  assert.equal(imp.pageRows.value.length, 50)

  imp.goTo(3)
  assert.equal(imp.meta.value.page, 3)
  assert.equal(imp.pageRows.value.length, 21)
  imp.goTo(99)
  assert.equal(imp.meta.value.page, 3, 'dibatasi ke halaman terakhir')
  imp.goTo(-4)
  assert.equal(imp.meta.value.page, 1)

  imp.goTo(2)
  imp.setQuery('pertanyaan 50?')
  assert.equal(imp.meta.value.page, 1, 'kembali ke halaman 1')
  assert.deepEqual(
    imp.pageRows.value.map((r) => r.question),
    ['Pertanyaan 50?'],
  )
  imp.setQuery('')

  imp.setStatus('problem')
  assert.deepEqual(
    imp.pageRows.value.map((r) => r.sku),
    ['XXX-1'],
  )
  imp.setStatus('')
  imp.setWarningOnly(true)
  assert.equal(imp.pageRows.value.length, 0)
  imp.setWarningOnly(false)

  assert.equal(calls.preview, 1)
  assert.equal(calls.commit, 0)
})

test('baris per halaman: pilihan 10 sampai 200, kembali ke halaman 1, nilai lain ditolak', async () => {
  const imp = await fresh()
  const [a] = await mock.listProducts()
  const lines = ['SKU,QUESTION,ANSWER']
  for (let i = 1; i <= 260; i++) lines.push(`${a.sku},Pertanyaan ${i}?,Jawaban ${i}.`)
  await imp.analyze(csv(lines.join('\n')))
  assert.equal(imp.perPage.value, 50)
  assert.equal(imp.meta.value.lastPage, 6)

  imp.goTo(3)
  imp.setPerPage(200)
  assert.equal(imp.perPage.value, 200)
  assert.equal(imp.pageRows.value.length, 200)
  assert.deepEqual(imp.meta.value, { page: 1, lastPage: 2, total: 260 })

  imp.setPerPage('25') // dari <select>: berupa teks
  assert.equal(imp.perPage.value, 25)
  assert.equal(imp.meta.value.lastPage, 11)

  for (const bad of [5, 7, 201, 1000, 'abc', null, undefined]) imp.setPerPage(bad)
  assert.equal(imp.perPage.value, 25)
})

test('centang: berubah di browser; baris sama dan bermasalah tidak bisa dicentang', async () => {
  const imp = await fresh()
  await imp.analyze(await sample())
  const row = (line) => imp.rows.value.find((r) => r.line === line)

  assert.equal(imp.toggle(row(3)), true)
  assert.equal(imp.selected.value.has(3), false)
  assert.equal(imp.selectedTotal.value, 1)
  assert.equal(imp.toggle(row(3)), true)
  assert.equal(imp.selectedTotal.value, 2)

  for (const line of [2, 5, 6, 7, 8]) {
    assert.equal(imp.toggle(row(line)), false, `baris ${line}`)
    assert.equal(imp.selected.value.has(line), false)
  }
  assert.equal(imp.selectedTotal.value, 2)
})

test('pilih / kosongkan semua per status berlaku untuk semua halaman; pilihan bertahan saat disaring', async () => {
  const imp = await fresh()
  const [a] = await mock.listProducts()
  const [first] = await mock.listFaqs(a.id)
  const lines = ['SKU,QUESTION,ANSWER', `${a.sku},"${first.question}","Jawaban diubah."`]
  for (let i = 1; i <= 120; i++) lines.push(`${a.sku},Pertanyaan ${i}?,Jawaban ${i}.`)
  await imp.analyze(csv(lines.join('\n')))
  assert.deepEqual(imp.counts.value, { new: 120, same: 0, changed: 1, problem: 0 })
  assert.equal(imp.selectedTotal.value, 120)

  imp.selectStatus('all', false)
  assert.equal(imp.selectedTotal.value, 0)
  assert.equal(imp.canCommit.value, false)

  imp.selectStatus('changed', true)
  assert.deepEqual(imp.selectedCounts.value, { new: 0, changed: 1 })
  imp.selectStatus('new', true)
  assert.deepEqual(imp.selectedCounts.value, { new: 120, changed: 1 })

  imp.setStatus('changed') // pilihan baris baru tetap ada walau tidak terlihat
  assert.equal(imp.pageRows.value.length, 1)
  assert.equal(imp.selectedTotal.value, 121)
  imp.selectStatus('all', false)
  assert.equal(imp.selectedTotal.value, 0)
})

test('simpan: mengirim berkas yang sama dan hanya nomor baris terpilih, lalu selesai', async () => {
  const sent = []
  const imp = await fresh(
    withApi({
      commitFaqImport: async (file, payload) => {
        sent.push({ file, payload })
        return mock.commitFaqImport(file, payload)
      },
    }),
  )
  const upload = await sample()
  await imp.analyze(upload)
  const [a] = await mock.listProducts()
  const before = (await mock.listFaqs(a.id)).length

  assert.equal(await imp.commit(), true)

  assert.equal(sent.length, 1)
  assert.equal(sent[0].file, upload, 'berkas yang sama dikirim lagi')
  assert.deepEqual(sent[0].payload, { new: [3, 4], changed: [] })
  assert.deepEqual(imp.result.value, { created: 2, updated: 0, skipped: 0 })
  assert.equal(imp.isDone.value, true)
  assert.equal(imp.isPreview.value, false)
  assert.equal(imp.busy.value, false)
  assert.equal((await mock.listFaqs(a.id)).length, before + 1)
  assert.equal(await imp.commit(), false, 'tidak bisa dua kali')
  assert.equal(sent.length, 1)
})

test('simpan tanpa pilihan tidak memanggil server', async () => {
  let calls = 0
  const imp = await fresh(withApi({ commitFaqImport: async () => (calls++, {}) }))
  await imp.analyze(await sample())
  imp.selectStatus('all', false)

  assert.equal(await imp.commit(), false)
  assert.equal(calls, 0)
})

test('simpan gagal: pesan tampil, pratinjau dan pilihan tetap, bisa dicoba lagi', async () => {
  let fail = true
  const imp = await fresh(
    withApi({
      commitFaqImport: async (file, payload) => {
        if (fail)
          throw new ApiError('Tidak dapat terhubung ke server. Pastikan backend berjalan.', 0)
        return mock.commitFaqImport(file, payload)
      },
    }),
  )
  await imp.analyze(await sample())

  assert.equal(await imp.commit(), false)
  assert.equal(imp.error.value, 'Tidak dapat terhubung ke server. Pastikan backend berjalan.')
  assert.equal(imp.isPreview.value, true)
  assert.equal(imp.selectedTotal.value, 2)
  assert.equal(imp.busy.value, false)

  fail = false
  assert.equal(await imp.commit(), true)
  assert.equal(imp.error.value, '')
  assert.equal(imp.result.value.created, 2)
})

test('selama menyimpan, centang dan simpan ganda diblokir', async () => {
  let release
  const gate = new Promise((resolve) => (release = resolve))
  let calls = 0
  const imp = await fresh(
    withApi({
      commitFaqImport: async (file, payload) => {
        calls++
        await gate
        return mock.commitFaqImport(file, payload)
      },
    }),
  )
  await imp.analyze(await sample())

  const first = imp.commit()
  assert.equal(imp.busy.value, true)
  assert.equal(imp.toggle(imp.rows.value.find((r) => r.line === 3)), false)
  assert.equal(imp.selectStatus('all', false), false)
  assert.equal(await imp.commit(), false, 'klik kedua diabaikan')
  release()
  assert.equal(await first, true)
  assert.equal(calls, 1)
  assert.equal(imp.busy.value, false)
})

test('hasil simpan memuat baris yang dilewati karena data berubah sejak pratinjau', async () => {
  const imp = await fresh()
  const upload = await sample()
  await imp.analyze(upload)
  const [a] = await mock.listProducts()

  await mock.createFaq(a.id, { question: 'Pertanyaan baru A?', answer: 'Jawaban orang lain.' })

  assert.equal(await imp.commit(), true)
  assert.deepEqual(imp.result.value, { created: 1, updated: 0, skipped: 1 })
})

test('ganti berkas: unggah lagi menggantikan pratinjau dan pilihan; reset membersihkan semuanya', async () => {
  const imp = await fresh()
  await imp.analyze(await sample())
  imp.selectStatus('all', false)
  imp.setQuery('baru')
  imp.setPerPage(25)

  await imp.analyze(await sample())
  assert.equal(imp.selectedTotal.value, 2, 'pilihan bawaan dipulihkan')
  assert.equal(imp.query.value, '')
  assert.equal(imp.perPage.value, 25, 'jumlah per halaman bertahan')

  imp.reset()
  assert.equal(imp.preview.value, null)
  assert.equal(imp.file.value, null)
  assert.equal(imp.selected.value.size, 0)
  assert.equal(imp.result.value, null)
  assert.equal(imp.canCommit.value, false)
  assert.equal(imp.isPreview.value, false)
  assert.equal(imp.isDone.value, false)
})

test('simpan: baris baru dan berubah dikirim terpisah, dan jawaban yang berubah diperbarui', async () => {
  const sent = []
  const imp = await fresh(
    withApi({
      commitFaqImport: async (file, payload) => {
        sent.push(payload)
        return mock.commitFaqImport(file, payload)
      },
    }),
  )
  const [a] = await mock.listProducts()
  const [first] = await mock.listFaqs(a.id)
  await imp.analyze(
    csv(
      `SKU,QUESTION,ANSWER\n${a.sku},"${first.question}","Jawaban yang diperbarui."\n${a.sku},Pertanyaan baru?,Jawaban baru.\n`,
    ),
  )
  assert.deepEqual(imp.counts.value, { new: 1, same: 0, changed: 1, problem: 0 })
  assert.deepEqual([...imp.selected.value], [3], 'yang berubah tidak dipilih otomatis')

  imp.selectStatus('changed', true)
  assert.equal(await imp.commit(), true)

  assert.deepEqual(sent, [{ new: [3], changed: [2] }])
  assert.deepEqual(imp.result.value, { created: 1, updated: 1, skipped: 0 })
  assert.equal(
    (await mock.listFaqs(a.id)).find((f) => f.id === first.id).answer,
    'Jawaban yang diperbarui.',
  )
})
