import { CapacitorSQLite, SQLiteConnection, type SQLiteDBConnection } from '@capacitor-community/sqlite'
import { type Box, BOXES, type Store } from './store'

/** The phone app keeps the same boxes in one SQLite file, encrypted by SQLCipher with a key from the key store of the phone. */
class Sqlite implements Store {
  constructor(private db: SQLiteDBConnection) {}
  async get<T>(box: Box, key: string) {
    const r = await this.db.query(`select v from ${box} where k = ?`, [key])
    return r.values?.[0] ? (JSON.parse(r.values[0].v) as T) : undefined
  }
  async all<T>(box: Box) { return ((await this.db.query(`select v from ${box} order by k`)).values ?? []).map((r) => JSON.parse(r.v) as T) }
  async put(box: Box, key: string, value: unknown) { await this.db.run(`insert or replace into ${box} (k, v) values (?, ?)`, [key, JSON.stringify(value)]) }
  async putAll(box: Box, rows: [string, unknown][]) {
    for (let i = 0; i < rows.length; i += 200) await this.db.executeSet(rows.slice(i, i + 200).map(([k, v]) => ({ statement: `insert or replace into ${box} (k, v) values (?, ?)`, values: [k, JSON.stringify(v)] })))
  }
  async del(box: Box, key: string) { await this.db.run(`delete from ${box} where k = ?`, [key]) }
  async clear(box?: Box) { for (const b of box ? [box] : BOXES) await this.db.execute(`delete from ${b}`) }
}

export async function openSqlite(name: string): Promise<Store> {
  const sqlite = new SQLiteConnection(CapacitorSQLite)
  if (!(await sqlite.isSecretStored()).result) {
    const bytes = crypto.getRandomValues(new Uint8Array(32))
    await sqlite.setEncryptionSecret([...bytes].map((b) => b.toString(16).padStart(2, '0')).join(''))
  }
  const have = (await sqlite.isConnection(name, false)).result
  const db = have ? await sqlite.retrieveConnection(name, false) : await sqlite.createConnection(name, true, 'secret', 1, false)
  await db.open()
  await db.execute(BOXES.map((b) => `create table if not exists ${b} (k text primary key, v text not null)`).join(';'))
  return new Sqlite(db)
}
