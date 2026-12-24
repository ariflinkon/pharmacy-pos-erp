import { type IDBPDatabase, openDB } from 'idb'
import { APP } from './api'

/** In a browser the interface of the app keeps its things as the web does. */
const inFile = async () => APP && (await import('./phone')).NATIVE

/**
 * What the counter keeps on this computer. The web keeps it in IndexedDB and the phone app in an encrypted SQLite file
 * (lib/sqlite.ts); nothing above this line knows which.
 */
export interface Store {
  get<T>(box: Box, key: string): Promise<T | undefined>
  all<T>(box: Box): Promise<T[]>
  put(box: Box, key: string, value: unknown): Promise<void>
  putAll(box: Box, rows: [string, unknown][]): Promise<void>
  del(box: Box, key: string): Promise<void>
  clear(box?: Box): Promise<void>
}

export const BOXES = ['meta', 'products', 'stock', 'medicines', 'bills', 'ops', 'done', 'people'] as const
export type Box = (typeof BOXES)[number]

class Idb implements Store {
  private db: Promise<IDBPDatabase>
  constructor(name: string) {
    this.db = openDB(name, 1, { upgrade(db) { for (const box of BOXES) db.createObjectStore(box) } })
  }
  async get<T>(box: Box, key: string) { return (await this.db).get(box, key) as Promise<T | undefined> }
  async all<T>(box: Box) { return (await this.db).getAll(box) as Promise<T[]> }
  async put(box: Box, key: string, value: unknown) { await (await this.db).put(box, value, key) }
  async putAll(box: Box, rows: [string, unknown][]) {
    const tx = (await this.db).transaction(box, 'readwrite')
    for (const [key, value] of rows) void tx.store.put(value, key)
    await tx.done
  }
  async del(box: Box, key: string) { await (await this.db).delete(box, key) }
  async clear(box?: Box) { const db = await this.db; for (const b of box ? [box] : BOXES) await db.clear(b) }
}

let store: Store | null = null
let opened = ''

/** One store for each shop and branch, so two shops on one computer never mix. */
export async function openStore(name: string): Promise<Store> {
  if (store && opened === name) return store
  opened = name
  store = await inFile() ? await (await import('./sqlite')).openSqlite(name) : new Idb(`pharmacy-${name}`)
  return store
}

export const local = (): Store => {
  if (!store) throw new Error('The store is not open yet.')
  return store
}

// Names and phones of customers, and illnesses for those who may see them, are locked with a key that the browser never gives out.
let secret: Promise<CryptoKey> | null = null
const key = () => secret ??= (async () => {
  const have = await local().get<CryptoKey>('meta', 'key')
  if (have) return have
  const made = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt'])
  await local().put('meta', 'key', made)
  return made
})()

export async function putSecret(box: Box, id: string, value: unknown) {
  if (await inFile()) return local().put(box, id, value) // the whole file is encrypted there
  const iv = crypto.getRandomValues(new Uint8Array(12))
  const data = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, await key(), new TextEncoder().encode(JSON.stringify(value)))
  await local().put(box, id, { iv, data })
}

export async function allSecret<T>(box: Box): Promise<T[]> {
  const rows = await local().all<any>(box)
  if (await inFile()) return rows
  const k = await key()
  return Promise.all(rows.map(async (r) => JSON.parse(new TextDecoder().decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: r.iv }, k, r.data))) as T))
}
export const forgetKey = () => { secret = null }
