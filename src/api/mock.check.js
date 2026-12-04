import assert from 'node:assert/strict'
import { test } from 'node:test'

// Node tidak punya localStorage: sediakan penyimpanan sederhana sebelum modul mock dimuat.
const store = new Map()
globalThis.localStorage = {
  getItem: (key) => (store.has(key) ? store.get(key) : null),
  setItem: (key, value) => store.set(key, String(value)),
  removeItem: (key) => store.delete(key),
}

const mock = await import('./mock.js')
const { tokenStorage } = await import('./token.js')
const { MOCK_ACCOUNTS } = await import('./mockAccounts.js')
const { ROLES } = await import('../lib/roles.js')
mock.setMockDelay(0)

async function loginAs(email) {
  const result = await mock.login(email, 'password')
  tokenStorage.set(result.token)
  return result
}

async function rejects(promise, status) {
  await assert.rejects(promise, (error) => error.name === 'ApiError' && error.status === status)
}

test('setiap role punya satu akun dengan kode {ROLE}01 (sama dengan seeder backend)', () => {
  for (const role of ROLES) {
    assert.ok(
      MOCK_ACCOUNTS.some((a) => a.role === role && a.login_code === `${role.toUpperCase()}01`),
    )
  }
  assert.ok(
    MOCK_ACCOUNTS.every((a) => !('email' in a)),
    'email tidak dipakai lagi',
  )
})

test('login berhasil mengembalikan token dan user tanpa kata sandi', async () => {
  const result = await mock.login('SPV01', 'password')
  assert.ok(result.token.startsWith('mock.'))
  assert.equal(result.user.role, 'spv')
  assert.equal(result.user.permissions.manage_users, true)
  assert.equal(result.user.login_code, 'SPV01')
  assert.ok(!('password' in result.user))
  assert.ok(!('failed_logins' in result.user))
})

test('kode tidak peka huruf besar/kecil dan spasi', async () => {
  const result = await mock.login('  staff01 ', 'password')
  assert.equal(result.user.role, 'staff')
})

test('kata sandi salah dan kode tak terdaftar menghasilkan pesan yang sama', async () => {
  const wrong = await mock.login('STAFF01', 'salah').catch((e) => e)
  const unknown = await mock.login('TIDAKADA', 'salah').catch((e) => e)
  assert.equal(wrong.status, 422)
  assert.equal(wrong.message, unknown.message)
  assert.deepEqual(wrong.errors, unknown.errors)
  assert.ok(wrong.errors.code[0])
})

test('akun nonaktif ditolak dengan pesan khusus', async () => {
  await assert.rejects(mock.login('NONAKTIF', 'password'), (error) => {
    return error.status === 422 && error.errors.code[0].includes('dinonaktifkan')
  })
})

test('me() tanpa token ditolak dengan 401', async () => {
  tokenStorage.clear()
  await rejects(mock.me(), 401)
})

test('me() dengan token mengembalikan user yang login', async () => {
  await loginAs('SPV01')
  assert.equal((await mock.me()).role, 'spv')
})

test('intern tidak boleh menulis FAQ (403), staff boleh', async () => {
  const payload = { question: 'Tes?', answer: 'Ya.' }

  await loginAs('INTERN01')
  await rejects(mock.createFaq(1, payload), 403)

  await loginAs('STAFF01')
  const created = await mock.createFaq(1, payload)
  assert.equal(created.product_id, 1)
  assert.ok(!('category' in created), 'FAQ tidak punya kategori')
  assert.ok((await mock.listFaqs(1)).some((f) => f.id === created.id))

  const updated = await mock.updateFaq(created.id, { ...payload, answer: 'Sudah diubah.' })
  assert.equal(updated.answer, 'Sudah diubah.')

  await mock.deleteFaq(created.id)
  assert.ok(!(await mock.listFaqs(1)).some((f) => f.id === created.id))
})

test('validasi FAQ: pertanyaan/jawaban kosong ditolak dengan 422', async () => {
  await loginAs('STAFF01')
  await assert.rejects(
    mock.createFaq(1, { question: ' ', answer: '' }),
    (error) => error.status === 422 && 'question' in error.errors && 'answer' in error.errors,
  )
})

test('daftar produk butuh login', async () => {
  tokenStorage.clear()
  await rejects(mock.listProducts(), 401)
  await loginAs('STAFF01')
  assert.ok((await mock.listProducts()).length > 0)
})

test('ringkasan beranda: jumlah FAQ dan produk', async () => {
  await loginAs('STAFF01')
  const overview = await mock.getOverview()
  assert.ok(overview.faq > 0)
  assert.equal(overview.products, (await mock.listProducts()).length)
})

const pdfFile = (name = 'ds.pdf', size = 2000) => ({ name, size })

test('wiring & datasheet: semua role bisa melihat', async () => {
  for (const role of ROLES) {
    await loginAs(`${role.toUpperCase()}01`)
    const wiring = await mock.listWiring(2)
    assert.equal(wiring.length, 2)
    assert.ok(wiring.every((w) => w.kind === 'diagram' && w.diagram.nodes.length >= 3))
    const sheet = await mock.getDatasheet(1)
    assert.ok(sheet.specs.length > 0)
    assert.ok(sheet.documents.length >= 1)
  }
})

test('unggah wiring: semua role kecuali intern, dengan validasi', async () => {
  await loginAs('INTERN01')
  await rejects(mock.createWiring(1, { title: 'x', file: pdfFile('a.png') }), 403)
  await rejects(mock.deleteWiring(1), 403)

  await loginAs('SPV01')
  await rejects(mock.createWiring(1, { title: '', file: pdfFile('a.png') }), 422)
  await rejects(mock.createWiring(1, { title: 'x', file: pdfFile('a.pdf') }), 422)

  const before = (await mock.listWiring(1)).length
  const created = await mock.createWiring(1, {
    title: ' Foto lapangan ',
    rev: '',
    file: pdfFile('foto.HEIC'),
  })
  assert.equal(created.title, 'Foto lapangan')
  assert.equal(created.kind, 'image')
  assert.equal(created.format, 'JPG')
  assert.equal(created.previewable, false)
  assert.equal(created.rev, '1')
  assert.equal((await mock.listWiring(1)).length, before + 1)
  assert.equal((await mock.getWiringImage(created.id)).name, 'foto.HEIC')

  await mock.deleteWiring(created.id)
  assert.equal((await mock.listWiring(1)).length, before)
  await rejects(mock.getWiringImage(created.id), 404)
})

test('unggah datasheet: hanya PDF, dan bisa diunduh kembali', async () => {
  await loginAs('INTERN01')
  await rejects(mock.createDatasheetDoc(1, { title: 'x', file: pdfFile() }), 403)

  await loginAs('ADMIN01')
  await rejects(mock.createDatasheetDoc(1, { title: 'x', file: pdfFile('a.png') }), 422)
  const doc = await mock.createDatasheetDoc(1, {
    title: 'Datasheet (EN)',
    rev: '4',
    file: pdfFile(),
  })
  assert.equal(doc.rev, '4')
  assert.equal((await mock.downloadDatasheet(doc.id)).name, 'ds.pdf')
  await mock.deleteDatasheetDoc(doc.id)
  await rejects(mock.downloadDatasheet(doc.id), 404)
})

test('datasheet contoh diunduh sebagai PDF', async () => {
  await loginAs('STAFF01')
  const [doc] = (await mock.getDatasheet(1)).documents
  const blob = await mock.downloadDatasheet(doc.id)
  assert.equal(blob.type, 'application/pdf')
  assert.ok((await blob.text()).startsWith('%PDF-1.4'))
})

test('ringkasan beranda menghitung wiring dan datasheet', async () => {
  await loginAs('STAFF01')
  mock.resetMock()
  const o = await mock.getOverview()
  assert.equal(o.wiring, 11)
  assert.equal(o.datasheet, 13)
})

test('tambah SKU: semua role kecuali intern, validasi, SKU unik, muncul di daftar dan datasheet', async () => {
  mock.resetMock()
  await loginAs('INTERN01')
  await rejects(mock.createProduct({ sku: 'X-1', name: 'X' }), 403)

  await loginAs('SPV01')
  await rejects(mock.createProduct({ sku: 'svr-1000', name: 'Duplikat' }), 422)
  await rejects(mock.createProduct({ sku: 'bad sku', name: 'x' }), 422)
  await rejects(mock.createProduct({ sku: 'N-1', name: '' }), 422)
  await rejects(
    mock.createProduct({ sku: 'N-1', name: 'x', specs: [{ label: 'a', value: '' }] }),
    422,
  )

  const before = (await mock.listProducts()).length
  const created = await mock.createProduct({
    sku: ' dht-22 ',
    name: ' Sensor DHT22 ',
    specs: [
      { label: 'Tegangan', value: '3,3 - 5 V' },
      { label: '', value: '' },
    ],
  })
  assert.equal(created.sku, 'DHT-22')
  assert.equal(created.name, 'Sensor DHT22')
  assert.equal((await mock.listProducts()).length, before + 1)
  assert.deepEqual((await mock.getDatasheet(created.id)).specs, [['Tegangan', '3,3 - 5 V']])
  assert.equal((await mock.getOverview()).products, before + 1)
  await rejects(mock.createProduct({ sku: 'DHT-22', name: 'Lagi' }), 422)
  mock.resetMock()
  assert.equal((await mock.listProducts()).length, before)
})

test('upselling & cross selling: semua role bisa lihat, intern tidak bisa tulis', async () => {
  mock.resetMock()
  for (const role of ROLES) {
    await loginAs(`${role.toUpperCase()}01`)
    const entries = await mock.listSelling(1)
    assert.ok(entries.length >= 2)
    assert.ok(entries.every((e) => e.target.sku && e.pitch && ['upsell', 'cross'].includes(e.type)))
  }
  await loginAs('INTERN01')
  await rejects(mock.createSelling(1, { type: 'upsell', target_id: 4, pitch: 'x' }), 403)
  await rejects(mock.updateSelling(1, { type: 'upsell', target_id: 2, pitch: 'x' }), 403)
  await rejects(mock.deleteSelling(1), 403)
})

test('upselling & cross selling: staff sampai role teratas bisa menambah, mengubah, menghapus', async () => {
  for (const role of ['staff', 'spv', 'admin']) {
    mock.resetMock()
    await loginAs(`${role.toUpperCase()}01`)
    const created = await mock.createSelling(2, {
      type: 'cross',
      target_id: '8',
      pitch: ' Pasang adaptor. ',
    })
    assert.equal(created.target.sku, 'PWR-12V5A', role)
    assert.equal(created.pitch, 'Pasang adaptor.')
    const updated = await mock.updateSelling(created.id, {
      type: 'upsell',
      target_id: 4,
      pitch: 'Baru',
    })
    assert.equal(updated.type, 'upsell')
    assert.equal(updated.target.sku, 'UPS-1200')
    await mock.deleteSelling(created.id)
    assert.ok(!(await mock.listSelling(2)).some((e) => e.id === created.id))
  }
})

test('upselling & cross selling: validasi dan duplikat', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  await rejects(mock.createSelling(1, { type: 'upsell', target_id: 1, pitch: 'x' }), 422) // diri sendiri
  await rejects(mock.createSelling(1, { type: 'upsell', target_id: 999, pitch: 'x' }), 422)
  await rejects(mock.createSelling(1, { type: 'upsell', target_id: 4, pitch: ' ' }), 422)
  await rejects(mock.createSelling(1, { type: 'upsell', target_id: 2, pitch: 'x' }), 422) // sudah ada
  await rejects(mock.createSelling(999, { type: 'upsell', target_id: 2, pitch: 'x' }), 404)
  await rejects(mock.updateSelling(999, { type: 'upsell', target_id: 2, pitch: 'x' }), 404)
  // mengubah entri tanpa mengganti tujuan tidak dianggap duplikat dirinya sendiri
  const [first] = await mock.listSelling(1)
  await mock.updateSelling(first.id, {
    type: first.type,
    target_id: first.target_id,
    pitch: 'Sama saja',
  })
})

test('produk baru punya daftar selling kosong dan bisa dipilih sebagai tujuan', async () => {
  mock.resetMock()
  await loginAs('SPV01')
  const p = await mock.createProduct({ sku: 'NEW-1', name: 'Baru' })
  assert.deepEqual(await mock.listSelling(p.id), [])
  const e = await mock.createSelling(1, { type: 'cross', target_id: p.id, pitch: 'Cocok.' })
  assert.equal(e.target.sku, 'NEW-1')
  mock.resetMock()
  assert.ok(!(await mock.listSelling(1)).some((x) => x.target.sku === 'NEW-1'))
})

const newUser = (extra = {}) => ({
  name: 'Orang Baru',
  login_code: 'BARU0001',
  role: 'staff',
  password: 'sandi-sementara-1',
  ...extra,
})

test('pengguna: hanya admin dan spv yang bisa mengelola', async () => {
  mock.resetMock()
  for (const role of ['staff', 'intern']) {
    await loginAs(`${role.toUpperCase()}01`)
    await rejects(mock.listUsers(), 403)
    await rejects(mock.createUser(newUser()), 403)
  }
})

test('pengguna: admin melihat semua, spv hanya staf di bawahnya', async () => {
  mock.resetMock()
  await loginAs('ADMIN01')
  assert.equal((await mock.listUsers()).length, MOCK_ACCOUNTS.length)

  await loginAs('SPV01')
  const roles = (await mock.listUsers()).map((u) => u.role)
  assert.ok(roles.length > 0)
  assert.ok(!roles.includes('admin') && !roles.includes('spv'))
  const row = (await mock.listUsers())[0]
  assert.ok(!('password' in row) && !('email' in row))
  assert.equal(typeof row.is_locked, 'boolean')
})

test('pengguna: akun baru berkode, sandi sementara wajib diganti, lalu bisa dipakai', async () => {
  mock.resetMock()
  await loginAs('SPV01')
  await rejects(mock.createUser(newUser({ role: 'spv' })), 422)
  await rejects(mock.createUser(newUser({ role: 'admin' })), 422)
  await rejects(mock.createUser(newUser({ login_code: 'STAFF01' })), 422) // kode kembar
  await rejects(mock.createUser(newUser({ login_code: 'ab' })), 422)
  await rejects(mock.createUser(newUser({ password: 'pendek123' })), 422) // kurang dari 10
  await rejects(mock.createUser(newUser({ employee_id: 'abc' })), 422)
  await rejects(mock.createUser(newUser({ employee_id: 100200 })), 422) // ID karyawan milik akun lain

  const created = await mock.createUser(newUser({ login_code: ' baru0001 ', employee_id: '7788' }))
  assert.equal(created.login_code, 'BARU0001')
  assert.equal(created.employee_id, 7788)
  assert.equal(created.must_change_password, true)
  assert.equal(created.role_label, 'Staff')
  assert.ok(!('password' in created))

  // kode kosong -> dibuat acak oleh server
  const auto = await mock.createUser(newUser({ login_code: '' }))
  assert.match(auto.login_code, /^[A-HJKMNP-Z2-9]{8}$/)

  // masuk dengan sandi sementara: hanya boleh me() dan ganti sandi
  const session = await mock.login('baru0001', 'sandi-sementara-1')
  tokenStorage.set(session.token)
  assert.equal(session.user.must_change_password, true)
  await rejects(mock.listProducts(), 403)
  await assert.rejects(mock.getOverview(), (e) => e.code === 'password_change_required')
  assert.equal((await mock.me()).login_code, 'BARU0001')

  await rejects(
    mock.changePassword({
      current_password: 'salah',
      password: 'sandi-pilihan-sendiri',
      password_confirmation: 'sandi-pilihan-sendiri',
    }),
    422,
  )
  await rejects(
    mock.changePassword({
      current_password: 'sandi-sementara-1',
      password: 'pendek',
      password_confirmation: 'pendek',
    }),
    422,
  )
  await rejects(
    mock.changePassword({
      current_password: 'sandi-sementara-1',
      password: 'sandi-pilihan-sendiri',
      password_confirmation: 'beda',
    }),
    422,
  )

  const done = await mock.changePassword({
    current_password: 'sandi-sementara-1',
    password: 'sandi-pilihan-sendiri',
    password_confirmation: 'sandi-pilihan-sendiri',
  })
  assert.equal(done.user.must_change_password, false)
  assert.ok((await mock.listProducts()).length > 0)
  await rejects(mock.login('BARU0001', 'sandi-sementara-1'), 422)
  await mock.login('BARU0001', 'sandi-pilihan-sendiri')
})

test('pengguna: ubah, reset sandi memaksa ganti lagi, nonaktifkan, hapus', async () => {
  mock.resetMock()
  await loginAs('SPV01')
  const created = await mock.createUser(newUser())
  const body = (extra = {}) => ({
    name: 'Nama Lain',
    login_code: 'BARU0001',
    role: 'intern',
    password: '',
    ...extra,
  })

  const updated = await mock.updateUser(created.id, body())
  assert.equal(updated.role, 'intern')
  assert.equal(updated.permissions.write_faq, false)
  assert.equal(
    updated.must_change_password,
    true,
    'tanpa reset, status sandi sementara tidak berubah',
  )

  await mock.updateUser(created.id, body({ login_code: 'KODEBARU' }))
  await rejects(mock.login('BARU0001', 'sandi-sementara-1'), 422) // kode lama tidak berlaku
  await mock.login('KODEBARU', 'sandi-sementara-1')

  // akun yang sudah mengganti sandinya lalu direset admin -> wajib ganti lagi
  const session = await mock.login('KODEBARU', 'sandi-sementara-1')
  tokenStorage.set(session.token)
  await mock.changePassword({
    current_password: 'sandi-sementara-1',
    password: 'sandi-pilihan-sendiri',
    password_confirmation: 'sandi-pilihan-sendiri',
  })
  await loginAs('SPV01')
  const reset = await mock.updateUser(
    created.id,
    body({ login_code: 'KODEBARU', password: 'sandi-reset-12345' }),
  )
  assert.equal(reset.must_change_password, true)
  await rejects(mock.login('KODEBARU', 'sandi-pilihan-sendiri'), 422)
  assert.equal((await mock.login('KODEBARU', 'sandi-reset-12345')).user.must_change_password, true)

  await loginAs('SPV01')
  await mock.updateUser(created.id, body({ login_code: 'KODEBARU', is_active: false }))
  await rejects(mock.login('KODEBARU', 'sandi-reset-12345'), 422)

  await mock.deleteUser(created.id)
  assert.ok(!(await mock.listUsers()).some((u) => u.id === created.id))
  await rejects(mock.deleteUser(created.id), 404)
})

test('pengguna: batas supervisor, akun sendiri, kode dan ID karyawan unik saat ubah', async () => {
  mock.resetMock()
  const me = await loginAs('SPV01')
  const adminId = MOCK_ACCOUNTS.find((a) => a.role === 'admin').id
  const staffAcc = MOCK_ACCOUNTS.find((a) => a.login_code === 'STAFF01')
  const body = (a, extra = {}) => ({
    name: a.name,
    login_code: a.login_code,
    employee_id: a.employee_id,
    role: a.role,
    ...extra,
  })

  await rejects(mock.updateUser(adminId, { name: 'x', login_code: 'ZZZZ', role: 'staff' }), 403)
  await rejects(mock.deleteUser(adminId), 403)
  await rejects(mock.unlockUser(adminId), 403)
  await rejects(mock.updateUser(me.user.id, body(me.user)), 403) // akun sendiri
  await rejects(mock.deleteUser(me.user.id), 403)
  await rejects(mock.updateUser(staffAcc.id, body(staffAcc, { role: 'spv' })), 422)
  await rejects(mock.updateUser(staffAcc.id, body(staffAcc, { login_code: 'SPV01' })), 422) // kode milik akun lain
  await rejects(
    mock.updateUser(
      staffAcc.id,
      body(staffAcc, {
        employee_id: MOCK_ACCOUNTS.find((a) => a.login_code === 'SPV01').employee_id,
      }),
    ),
    422,
  )
  await mock.updateUser(staffAcc.id, body(staffAcc, { name: 'Nama Baru' })) // kode dan ID sendiri tidak dianggap kembar

  await loginAs('ADMIN01')
  await mock.updateUser(MOCK_ACCOUNTS.find((a) => a.role === 'spv').id, {
    name: 'Spv Baru',
    login_code: 'SPV01',
    role: 'admin',
  })
})

test('penguncian: 10 kali salah sandi mengunci akun, admin bisa membuka kuncinya', async () => {
  mock.resetMock()
  for (let i = 0; i < 10; i++) await rejects(mock.login('STAFF01', 'salah'), 422)

  // terkunci: sandi benar pun ditolak dengan pesan yang sama
  const locked = await mock.login('STAFF01', 'password').catch((e) => e)
  const wrong = await mock.login('STAFF01', 'salah').catch((e) => e)
  assert.equal(locked.status, 422)
  assert.equal(locked.message, wrong.message)

  await loginAs('SPV01')
  const row = (await mock.listUsers()).find((u) => u.login_code === 'STAFF01')
  assert.equal(row.is_locked, true)

  const unlocked = await mock.unlockUser(row.id)
  assert.equal(unlocked.is_locked, false)
  await mock.login('STAFF01', 'password')
})

test('penguncian: login berhasil mengembalikan hitungan gagal ke nol', async () => {
  mock.resetMock()
  for (let i = 0; i < 9; i++) await rejects(mock.login('SPV01', 'salah'), 422)
  await mock.login('SPV01', 'password') // berhasil sebelum mencapai batas
  for (let i = 0; i < 9; i++) await rejects(mock.login('SPV01', 'salah'), 422)
  await mock.login('SPV01', 'password') // masih belum terkunci
})

test('akun sendiri: ubah nama dan keluar dari semua perangkat', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  assert.equal((await mock.updateProfile({ name: '  Nama Baru ' })).name, 'Nama Baru')
  await rejects(mock.updateProfile({ name: ' ' }), 422)
  await mock.logoutAll()
})

// ---------------------------------------------------------------- impor SKU
// Mencerminkan tes Feature backend (SkuImportTest): alur dan pesan yang sama.

const csvFile = (text, name = 'master.csv') => new File([text], name, { type: 'text/csv' })

async function sampleCsv() {
  const first = (await mock.listProducts())[0]
  return {
    first,
    text: [
      'SKU;Nama Produk',
      `${first.sku};${first.name}`, // baris 2: sama
      `${(await mock.listProducts())[1].sku};Nama baru dari berkas`, // baris 3: berubah
      'IMP-0001;Produk impor satu', // baris 4: baru
      'IMP-0002;Produk impor dua', // baris 5: baru
      'BAD SKU;SKU ada spasi', // baris 6: bermasalah
      'IMP-0005;', // baris 7: bermasalah (nama kosong)
      'imp-0001;Produk impor satu', // baris 8: duplikat persis -> sama
    ].join('\n'),
  }
}

test('impor SKU: intern tidak boleh memakai endpoint impor, role lain boleh', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await sampleCsv()
  const batch = await mock.importSku(csvFile(text))

  await loginAs('INTERN01')
  await rejects(mock.importSku(csvFile(text)), 403)
  await rejects(mock.getImport(batch.id), 403)
  await rejects(mock.listImportRows(batch.id), 403)
  await rejects(mock.selectImportRows(batch.id, { selected: true, status: 'all' }), 403)
  await rejects(mock.commitImport(batch.id), 403)
  await rejects(mock.discardImport(batch.id), 403)

  for (const code of ['SPV01', 'ADMIN01']) {
    await loginAs(code)
    assert.equal((await mock.importSku(csvFile(text))).status, 'preview', code)
  }
})

test('impor SKU: hanya pemilik dan Admin yang bisa melihat impor', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await sampleCsv()
  const batch = await mock.importSku(csvFile(text))

  await loginAs('SPV01')
  await rejects(mock.getImport(batch.id), 403)
  await rejects(mock.commitImport(batch.id), 403)
  await loginAs('ADMIN01')
  assert.equal((await mock.getImport(batch.id)).id, batch.id)
  await rejects(mock.getImport(99999), 404)
})

test('impor SKU: pratinjau, hitungan, dan pilihan bawaan', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await sampleCsv()
  const productsBefore = (await mock.listProducts()).length

  const batch = await mock.importSku(csvFile(text, 'SKU master.csv'))
  assert.equal(batch.kind, 'sku')
  assert.equal(batch.filename, 'SKU master.csv')
  assert.equal(batch.status, 'preview')
  assert.equal(batch.expired, false)
  assert.equal(batch.total_rows, 7)
  assert.deepEqual(batch.counts, { new: 2, same: 2, changed: 1, problem: 2 })
  assert.deepEqual(batch.selected, { new: 2, changed: 0 })
  assert.equal(batch.warnings, 0)
  assert.equal(batch.result, null)
  assert.equal((await mock.listProducts()).length, productsBefore, 'unggah tidak menyentuh produk')

  const { data } = await mock.listImportRows(batch.id, { per_page: 100 })
  assert.deepEqual(
    data.map((r) => [r.line, r.status]),
    [
      [2, 'same'],
      [3, 'changed'],
      [4, 'new'],
      [5, 'new'],
      [6, 'problem'],
      [7, 'problem'],
      [8, 'same'],
    ],
  )
  assert.equal(data[1].selected, false, 'perubahan nama tidak dipilih otomatis')
  assert.ok(data[1].existing_name)
  assert.equal(data[2].selected, true)
  assert.match(data[6].message, /baris 4/)
  assert.deepEqual(Object.keys(data[0]).sort(), [
    'existing_name',
    'id',
    'line',
    'message',
    'name',
    'selected',
    'sku',
    'status',
    'warning',
  ])
})

test('impor SKU: baris berhalaman, disaring, dan dicari', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const lines = ['SKU,Nama Produk']
  for (let i = 1; i <= 25; i++) {
    lines.push(
      `P-${String(i).padStart(3, '0')},${i === 7 ? 'Diskon 100% asli_ori' : `Produk ${i}`}`,
    )
  }
  const batch = await mock.importSku(csvFile(lines.join('\n')))

  const page1 = await mock.listImportRows(batch.id, { per_page: 10 })
  assert.deepEqual(page1.meta, { current_page: 1, last_page: 3, per_page: 10, total: 25 })
  assert.deepEqual(
    page1.data.map((r) => r.line),
    [2, 3, 4, 5, 6, 7, 8, 9, 10, 11],
  )
  assert.equal((await mock.listImportRows(batch.id, { per_page: 10, page: 3 })).data.length, 5)
  assert.equal((await mock.listImportRows(batch.id)).meta.per_page, 50)
  assert.equal((await mock.listImportRows(batch.id, { status: 'problem' })).data.length, 0)

  const q = async (text) => (await mock.listImportRows(batch.id, { q: text, per_page: 100 })).data
  assert.deepEqual(
    (await q('p-013')).map((r) => r.sku),
    ['P-013'],
  )
  assert.equal((await q('PRODUK')).length, 24)
  assert.equal((await q('100%')).length, 1)
  assert.equal((await q('a_li')).length, 0, '_ adalah huruf biasa')
  assert.equal((await q('%')).length, 1)

  await rejects(mock.listImportRows(batch.id, { status: 'aneh' }), 422)
  await rejects(mock.listImportRows(batch.id, { per_page: 5 }), 422)
  await rejects(mock.listImportRows(batch.id, { per_page: 201 }), 422)
  for (const size of [10, 25, 50, 100, 200]) {
    assert.equal((await mock.listImportRows(batch.id, { per_page: size })).meta.per_page, size)
  }
  await rejects(mock.listImportRows(batch.id, { page: 0 }), 422)
})

test('impor SKU: pilihan per status dan per id; baris sama/bermasalah tak bisa dipilih', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await sampleCsv()
  const batch = await mock.importSku(csvFile(text))
  const rowAt = async (line) =>
    (await mock.listImportRows(batch.id, { per_page: 100 })).data.find((r) => r.line === line)

  assert.deepEqual(
    (await mock.selectImportRows(batch.id, { selected: false, status: 'new' })).selected,
    { new: 0, changed: 0 },
  )
  assert.deepEqual(
    (await mock.selectImportRows(batch.id, { selected: true, status: 'changed' })).selected,
    { new: 0, changed: 1 },
  )
  assert.deepEqual(
    (await mock.selectImportRows(batch.id, { selected: true, status: 'all' })).selected,
    { new: 2, changed: 1 },
  )
  const four = await rowAt(4)
  assert.deepEqual(
    (await mock.selectImportRows(batch.id, { selected: false, ids: [four.id] })).selected,
    { new: 1, changed: 1 },
  )

  const blocked = [
    (await rowAt(2)).id,
    (await rowAt(6)).id,
    (await rowAt(7)).id,
    (await rowAt(8)).id,
  ]
  const after = await mock.selectImportRows(batch.id, { selected: true, ids: blocked })
  assert.deepEqual(after.selected, { new: 1, changed: 1 })

  await rejects(mock.selectImportRows(batch.id, {}), 422)
  await rejects(mock.selectImportRows(batch.id, { selected: true }), 422)
  await rejects(mock.selectImportRows(batch.id, { selected: true, status: 'same' }), 422)
  await rejects(mock.selectImportRows(batch.id, { selected: true, ids: [] }), 422)
})

test('impor SKU: simpan membuat produk baru dan memperbarui hanya nama yang dipilih', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await sampleCsv()
  const products = await mock.listProducts()
  const batch = await mock.importSku(csvFile(text))

  const done = await mock.commitImport(batch.id)
  assert.equal(done.status, 'committed')
  assert.deepEqual(done.result, { created: 2, updated: 0, skipped: 0 })
  assert.ok(done.committed_at)

  const after = await mock.listProducts()
  assert.equal(after.length, products.length + 2)
  assert.deepEqual(
    after.filter((p) => p.sku.startsWith('IMP-')).map((p) => [p.sku, p.name]),
    [
      ['IMP-0001', 'Produk impor satu'],
      ['IMP-0002', 'Produk impor dua'],
    ],
  )
  assert.equal(after.find((p) => p.sku === products[1].sku).name, products[1].name, 'tidak dipilih')

  // Impor kedua dengan nama yang dipilih: produk bawaan pun bisa diganti namanya.
  const second = await mock.importSku(csvFile(text))
  assert.equal(second.counts.changed, 1)
  assert.equal(second.counts.same, 4, '1 sama + 2 baru yang sudah tersimpan + 1 duplikat')
  await mock.selectImportRows(second.id, { selected: true, status: 'changed' })
  assert.deepEqual((await mock.commitImport(second.id)).result, {
    created: 0,
    updated: 1,
    skipped: 0,
  })
  assert.equal(
    (await mock.listProducts()).find((p) => p.sku === products[1].sku).name,
    'Nama baru dari berkas',
  )
})

test('impor SKU: simpan butuh pilihan, dan tidak bisa dua kali', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await sampleCsv()
  const batch = await mock.importSku(csvFile(text))

  await mock.selectImportRows(batch.id, { selected: false, status: 'all' })
  await assert.rejects(
    mock.commitImport(batch.id),
    (e) => e.status === 422 && e.message === 'Belum ada baris yang dipilih.',
  )
  await mock.selectImportRows(batch.id, { selected: true, status: 'new' })
  await mock.commitImport(batch.id)

  await assert.rejects(
    mock.commitImport(batch.id),
    (e) => e.status === 409 && e.message === 'Impor ini sudah disimpan.',
  )
  await rejects(mock.selectImportRows(batch.id, { selected: true, status: 'all' }), 409)
  await assert.rejects(
    mock.discardImport(batch.id),
    (e) => e.status === 409 && e.message === 'Impor yang sudah disimpan tidak bisa dibatalkan.',
  )
})

test('impor SKU: saat simpan, baris yang usang dilewati (data berubah sejak pratinjau)', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await sampleCsv()
  const batch = await mock.importSku(csvFile(text))
  await mock.selectImportRows(batch.id, { selected: true, status: 'changed' })

  // Sejak pratinjau, IMP-0001 dibuat orang lain.
  await mock.createProduct({ sku: 'IMP-0001', name: 'Dibuat orang lain', specs: [] })

  const done = await mock.commitImport(batch.id)
  assert.deepEqual(done.result, { created: 1, updated: 1, skipped: 1 })
  const list = await mock.listProducts()
  assert.equal(list.find((p) => p.sku === 'IMP-0001').name, 'Dibuat orang lain')
  assert.equal(list.filter((p) => p.sku === 'IMP-0001').length, 1)
})

test('impor SKU: pratinjau kedaluwarsa tidak bisa diubah atau disimpan, tetapi bisa dibatalkan', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await sampleCsv()
  const batch = await mock.importSku(csvFile(text))

  const realNow = Date.now
  Date.now = () => realNow() + 25 * 60 * 60 * 1000
  try {
    assert.equal((await mock.getImport(batch.id)).expired, true)
    await assert.rejects(
      mock.commitImport(batch.id),
      (e) =>
        e.status === 409 &&
        e.message === 'Pratinjau sudah kedaluwarsa (lebih dari 24 jam). Unggah ulang berkasnya.',
    )
    await rejects(mock.selectImportRows(batch.id, { selected: true, status: 'all' }), 409)
    assert.equal(await mock.discardImport(batch.id), null)
  } finally {
    Date.now = realNow
  }
})

test('impor SKU: batalkan membuang pratinjau tanpa menyentuh produk', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await sampleCsv()
  const before = (await mock.listProducts()).length
  const batch = await mock.importSku(csvFile(text))

  assert.equal(await mock.discardImport(batch.id), null)
  assert.equal((await mock.listProducts()).length, before)
  assert.equal((await mock.getImport(batch.id)).status, 'discarded')
  assert.equal((await mock.listImportRows(batch.id)).data.length, 0)
  await assert.rejects(
    mock.commitImport(batch.id),
    (e) => e.status === 409 && e.message === 'Impor ini sudah dibatalkan.',
  )
  await assert.rejects(
    mock.discardImport(batch.id),
    (e) => e.status === 409 && e.message === 'Impor ini sudah dibatalkan.',
  )
})

test('impor SKU: berkas yang tidak layak ditolak dengan pesan pada kolom file', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const fileMessage = async (file) => {
    try {
      await mock.importSku(file)
    } catch (e) {
      assert.equal(e.status, 422)
      return e.errors.file[0]
    }
    assert.fail('seharusnya ditolak')
  }

  assert.match(await fileMessage(null), /Pilih berkas/)
  assert.equal(
    await fileMessage(csvFile('x', 'daftar.pdf')),
    'Format berkas harus .xlsx atau .csv.',
  )
  assert.match(await fileMessage(csvFile('', 'kosong.csv')), /kosong/)
  assert.match(
    await fileMessage(csvFile('x', 'master.xlsx')),
    /Mode contoh hanya bisa membaca \.csv/,
  )
  assert.match(
    await fileMessage(csvFile('Barang;Harga\nA;1\n')),
    /Kolom SKU dan Nama Produk tidak ditemukan.*"Barang"/,
  )
  assert.equal(
    await fileMessage(csvFile('SKU;Nama Produk\n')),
    'Tidak ada baris data di bawah judul kolom.',
  )

  const many = ['SKU;Nama Produk', ...Array.from({ length: 5001 }, (_, i) => `S-${i};P ${i}`)].join(
    '\n',
  )
  assert.equal(
    await fileMessage(csvFile(many)),
    'Berkas berisi 5.001 baris data; batas per impor 5.000 baris. Bagi menjadi beberapa berkas.',
  )
})

test('impor SKU: berkas master ukuran penuh (2.569 baris) diimpor sekaligus', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const before = (await mock.listProducts()).length
  const rows = ['SKU,Nama Produk']
  for (let i = 1; i <= 2569; i++) rows.push(`SKU-${String(i).padStart(5, '0')},Produk nomor ${i}`)

  const batch = await mock.importSku(csvFile(rows.join('\r\n')))
  assert.equal(batch.total_rows, 2569)
  assert.deepEqual(batch.counts, { new: 2569, same: 0, changed: 0, problem: 0 })
  const last = await mock.listImportRows(batch.id, { status: 'new', per_page: 100, page: 26 })
  assert.equal(last.data.length, 69)
  assert.equal(last.meta.last_page, 26)

  assert.deepEqual((await mock.commitImport(batch.id)).result, {
    created: 2569,
    updated: 0,
    skipped: 0,
  })
  assert.equal((await mock.listProducts()).length, before + 2569)
})

// ---------------------------------------------------------------- impor FAQ
// Mencerminkan tes Feature backend (FaqImportTest): tanpa penampung, berkas dianalisis ulang saat simpan.

async function faqSample() {
  const [a, b] = await mock.listProducts()
  const [first] = await mock.listFaqs(a.id)
  return {
    a,
    b,
    first,
    text: [
      'SKU;NAME;QUESTION;ANSWER;CROSS;UP',
      `${a.sku};x;${first.question};${first.answer};;`, // baris 2: sama
      `${a.sku};x;Pertanyaan baru A?;Jawaban baru A.;;`, // baris 3: baru
      `${b.sku};x;Pertanyaan baru B?;Jawaban baru B.;;`, // baris 4: baru
      `XXX-9;x;Q?;A.;;`, // baris 5: bermasalah (SKU tidak terdaftar)
      `${a.sku};x;Kosong?;;;`, // baris 6: bermasalah (jawaban kosong)
      `${b.sku};x;Pertanyaan dobel?;Jawaban satu.;;`, // baris 7 dan 8: konflik
      `${b.sku};x;Pertanyaan dobel?;Jawaban dua.;;`,
    ].join('\n'),
  }
}

test('impor FAQ: intern tidak boleh, role lain boleh', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await faqSample()

  await loginAs('INTERN01')
  await rejects(mock.previewFaqImport(csvFile(text)), 403)
  await rejects(mock.commitFaqImport(csvFile(text), { new: [3], changed: [] }), 403)

  for (const code of ['STAFF01', 'SPV01', 'ADMIN01']) {
    await loginAs(code)
    assert.equal((await mock.previewFaqImport(csvFile(text))).total_rows, 7, code)
  }
})

test('impor FAQ: pratinjau menganalisis tanpa menulis apa pun', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { a, b, first, text } = await faqSample()
  const before = [(await mock.listFaqs(a.id)).length, (await mock.listFaqs(b.id)).length]
  const products = (await mock.listProducts()).length

  const preview = await mock.previewFaqImport(csvFile(text, 'FAQ master.csv'))

  assert.equal(preview.filename, 'FAQ master.csv')
  assert.equal(preview.total_rows, 7)
  assert.deepEqual(preview.counts, { new: 2, same: 1, changed: 0, problem: 4 })
  assert.equal(preview.warnings, 0)
  assert.deepEqual(preview.ignored_columns, ['NAME', 'CROSS', 'UP'])
  assert.deepEqual(
    preview.rows.map((r) => [r.line, r.status]),
    [
      [2, 'same'],
      [3, 'new'],
      [4, 'new'],
      [5, 'problem'],
      [6, 'problem'],
      [7, 'problem'],
      [8, 'problem'],
    ],
  )
  assert.equal(preview.rows[0].existing_id, first.id)
  assert.equal(preview.rows[1].selected, true)
  assert.equal(
    preview.rows[3].message,
    'SKU tidak terdaftar. Tambahkan produknya dulu lewat Impor SKU.',
  )
  assert.match(preview.rows[5].message, /baris 7, 8 dengan jawaban berbeda/)

  assert.deepEqual([(await mock.listFaqs(a.id)).length, (await mock.listFaqs(b.id)).length], before)
  assert.equal((await mock.listProducts()).length, products)
})

test('impor FAQ: simpan hanya baris terpilih; produk tidak tersentuh', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { a, b, first, text } = await faqSample()
  const products = await mock.listProducts()
  const countA = (await mock.listFaqs(a.id)).length

  const result = await mock.commitFaqImport(csvFile(text), { new: [3, 4], changed: [] })

  assert.deepEqual(result, { created: 2, updated: 0, skipped: 0 })
  const faqsA = await mock.listFaqs(a.id)
  assert.equal(faqsA.length, countA + 1)
  assert.equal(faqsA.at(-1).question, 'Pertanyaan baru A?')
  assert.equal(faqsA.find((f) => f.id === first.id).answer, first.answer, 'FAQ lama tetap')
  assert.equal((await mock.listFaqs(b.id)).at(-1).answer, 'Jawaban baru B.')
  assert.deepEqual(await mock.listProducts(), products)
})

test('impor FAQ: jawaban yang berubah hanya diperbarui bila dipilih, pertanyaan ikut sesuai berkas', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { a, first } = await faqSample()
  const text = `SKU,QUESTION,ANSWER\n${a.sku},"${first.question.toLowerCase()}","Jawaban yang diperbarui."\n`

  const preview = await mock.previewFaqImport(csvFile(text))
  assert.equal(preview.rows[0].status, 'changed')
  assert.equal(preview.rows[0].selected, false)
  assert.equal(preview.rows[0].existing_answer, first.answer)

  assert.deepEqual(await mock.commitFaqImport(csvFile(text), { new: [], changed: [2] }), {
    created: 0,
    updated: 1,
    skipped: 0,
  })
  const updated = (await mock.listFaqs(a.id)).find((f) => f.id === first.id)
  assert.equal(updated.answer, 'Jawaban yang diperbarui.')
  assert.equal(updated.question, first.question.toLowerCase())
})

test('impor FAQ: baris yang usang sejak pratinjau dilewati, bukan menimpa', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { a, text } = await faqSample()

  // Sejak pratinjau: orang lain membuat "Pertanyaan baru A?" untuk produk A dengan jawaban lain.
  await mock.createFaq(a.id, { question: 'Pertanyaan baru A?', answer: 'Jawaban orang lain.' })

  const result = await mock.commitFaqImport(csvFile(text), { new: [3, 4], changed: [] })

  assert.deepEqual(result, { created: 1, updated: 0, skipped: 1 })
  const same = (await mock.listFaqs(a.id)).filter((f) => f.question === 'Pertanyaan baru A?')
  assert.equal(same.length, 1)
  assert.equal(same[0].answer, 'Jawaban orang lain.')
})

test('impor FAQ: baris sama/bermasalah/tidak ada diabaikan walau dikirim; simpan dua kali tidak menggandakan', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { a, text } = await faqSample()
  const count = (await mock.listFaqs(a.id)).length

  assert.deepEqual(
    await mock.commitFaqImport(csvFile(text), { new: [2, 5, 6, 7, 8, 999], changed: [3] }),
    {
      created: 0,
      updated: 0,
      skipped: 7,
    },
  )
  assert.equal((await mock.listFaqs(a.id)).length, count)

  assert.equal((await mock.commitFaqImport(csvFile(text), { new: [3, 4], changed: [] })).created, 2)
  assert.deepEqual(await mock.commitFaqImport(csvFile(text), { new: [3, 4], changed: [] }), {
    created: 0,
    updated: 0,
    skipped: 2,
  })
  assert.equal((await mock.listFaqs(a.id)).length, count + 1)
})

test('impor FAQ: simpan butuh pilihan dan nomor baris yang sah', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const { text } = await faqSample()

  await assert.rejects(
    mock.commitFaqImport(csvFile(text), { new: [], changed: [] }),
    (e) => e.status === 422 && e.message === 'Belum ada baris yang dipilih.',
  )
  await assert.rejects(mock.commitFaqImport(csvFile(text)), (e) => e.status === 422)
  for (const bad of [{ new: ['a'] }, { new: [0] }, { new: [3, 3] }, { changed: [1.5] }]) {
    await rejects(mock.commitFaqImport(csvFile(text), bad), 422)
  }
})

test('impor FAQ: berkas yang tidak layak ditolak dengan pesan pada kolom file', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const fileMessage = async (file) => {
    try {
      await mock.previewFaqImport(file)
    } catch (e) {
      assert.equal(e.status, 422)
      return e.errors.file[0]
    }
    assert.fail('seharusnya ditolak')
  }

  assert.equal(await fileMessage(csvFile('x', 'faq.pdf')), 'Format berkas harus .xlsx atau .csv.')
  assert.match(await fileMessage(csvFile('x', 'faq.xlsx')), /Mode contoh hanya bisa membaca \.csv/)
  assert.match(
    await fileMessage(csvFile('SKU;QUESTION\nA;B\n')),
    /"Jawaban" \(ANSWER\) tidak ditemukan/,
  )
  assert.equal(
    await fileMessage(csvFile('SKU;QUESTION;ANSWER\n')),
    'Tidak ada baris data di bawah judul kolom.',
  )
})

test('impor FAQ: 2.000 FAQ diproses sekaligus', async () => {
  mock.resetMock()
  await loginAs('STAFF01')
  const [a] = await mock.listProducts()
  const answer = 'Jawaban panjang untuk contoh pengujian skala. '.repeat(9)
  const lines = ['SKU;QUESTION;ANSWER']
  for (let n = 0; n < 2000; n++) lines.push(`${a.sku};Pertanyaan nomor ${n}?;${answer}${n}`)
  const before = (await mock.listFaqs(a.id)).length

  const preview = await mock.previewFaqImport(csvFile(lines.join('\r\n')))
  assert.deepEqual(preview.counts, { new: 2000, same: 0, changed: 0, problem: 0 })

  const picked = preview.rows.map((r) => r.line)
  assert.deepEqual(
    await mock.commitFaqImport(csvFile(lines.join('\r\n')), { new: picked, changed: [] }),
    {
      created: 2000,
      updated: 0,
      skipped: 0,
    },
  )
  assert.equal((await mock.listFaqs(a.id)).length, before + 2000)
  assert.deepEqual((await mock.previewFaqImport(csvFile(lines.join('\r\n')))).counts, {
    new: 0,
    same: 2000,
    changed: 0,
    problem: 0,
  })
})
