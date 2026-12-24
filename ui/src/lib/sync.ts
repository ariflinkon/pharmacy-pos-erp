import { call, Offline } from './api'
import { pull, sawServer } from './data'
import { local } from './store'
import { useSession } from './session'

export interface Op { uuid: string; type: string; data: Record<string, unknown>; at: number; title?: string; products?: number[]; error?: { code: string; bn: string; en: string } }

/** Work done without internet waits here, in order, until the server has taken it. Nothing leaves this list by itself except when it was taken. */
export async function queue(op: Op) {
  await local().put('ops', `${String(op.at).padStart(12, '0')}-${op.uuid}`, op)
  await countOps()
}

export async function countOps() {
  const ops = await local().all<Op>('ops')
  useSession.setState({ waiting: ops.filter((o) => !o.error).length, refused: ops.filter((o) => o.error).length })
  return ops
}

let busy: Promise<void> | null = null
export const push = () => (busy ??= send().finally(() => { busy = null }))

async function send() {
  const ops = (await local().all<Op>('ops')).filter((o) => !o.error).sort((a, b) => a.at - b.at)
  for (let i = 0; i < ops.length; i += 20) {
    const part = ops.slice(i, i + 20)
    const a = await call<{ now: number; done: { uuid: string; ok: boolean; retry?: boolean; answer?: any; error?: Op['error'] }[] }>('POST', 'sync/push', { ops: part.map(({ uuid, type, data }) => ({ uuid, type, data })) }, 60)
    sawServer(a.now)
    for (const d of a.done) {
      const op = part.find((o) => o.uuid === d.uuid)
      if (!op) continue
      const key = `${String(op.at).padStart(12, '0')}-${op.uuid}`
      if (d.ok) {
        await local().del('ops', key)
        if (op.type === 'sale' && d.answer) await local().put('done', op.uuid, d.answer)
      } else if (!d.retry) await local().put('ops', key, { ...op, error: d.error })
    }
  }
  await countOps()
}

export async function sync() {
  try {
    await push()
    await pull()
    useSession.setState({ sent: true })
  } catch (e) { if (!(e instanceof Offline)) console.warn('Sync will be tried again.', (e as Error).message) }
}

let timer = 0
/** Soon after a sale, and every half minute anyway. */
export function sendSoon(ms = 1500) { clearTimeout(timer); timer = window.setTimeout(sync, ms) }

export function keepSyncing() {
  const every = window.setInterval(() => { if (useSession.getState().state === 'in' && !document.hidden) void sync() }, 30000)
  const back = () => void sync()
  window.addEventListener('online', back)
  return () => { clearInterval(every); window.removeEventListener('online', back) }
}

export async function retry(op: Op) { const { error: _, ...rest } = op; await local().put('ops', `${String(op.at).padStart(12, '0')}-${op.uuid}`, rest); await countOps(); await sync() }
