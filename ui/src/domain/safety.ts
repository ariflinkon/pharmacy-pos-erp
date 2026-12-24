/** The same as app/Domain/Safety.php, checked against shared/cases/safety.json. No medical fact is written here. */
export interface Drug { key: number | string; name: string; ingredients: { name: string; strength?: string | null }[]; perDay?: number | null; current?: boolean }
export interface Health { allergies?: string[]; ageMonths?: number | null; pregnant?: boolean; lactating?: boolean }
export interface Rule { id: number | string; type: string; a: string; b?: string | null; level: number; limits?: Record<string, number> | null; bn: string; en?: string | null }
export interface Alert { rule: string; level: number; keys: (number | string)[]; bn: string; en: string }

const low = (s?: string | null) => (s ?? '').trim().toLowerCase()

export function check(drugs: Drug[], health: Health, rules: Rule[]): Alert[] {
  const found = new Map<string, Alert>()
  const add = (rule: string, level: number, keys: (number | string)[], bn: string, en: string) => {
    const id = `${rule}|${keys.join(',')}`
    if (!found.has(id)) found.set(id, { rule, level, keys, bn, en })
  }
  const has = new Map<string, number[]>()
  drugs.forEach((drug, n) => drug.ingredients.forEach((one) => has.set(low(one.name), [...(has.get(low(one.name)) ?? []), n])))
  const fresh = (n: number) => !drugs[n].current
  for (const [name, list] of has) {
    for (let i = 0; i < list.length; i++) {
      for (let j = i + 1; j < list.length; j++) {
        const [x, y] = [drugs[list[i]], drugs[list[j]]]
        if (x.key !== y.key && (fresh(list[i]) || fresh(list[j]))) add(`same:${name}`, 2, [x.key, y.key], `একই উপাদান দুবার: ${x.name} ও ${y.name}`, `Same ingredient twice: ${x.name} and ${y.name}`)
      }
    }
  }
  const allergies = (health.allergies ?? []).map(low)
  for (const allergy of allergies) {
    for (const n of has.get(allergy) ?? []) {
      if (fresh(n)) add(`allergy:${allergy}`, 1, [drugs[n].key], `রোগীর এই উপাদানে অ্যালার্জি লেখা আছে: ${drugs[n].name}`, `The patient is noted as allergic to this: ${drugs[n].name}`)
    }
  }
  for (const r of rules) {
    const say = (on: number[]) => add(`set:${r.id}`, r.level, on.map((n) => drugs[n].key), r.bn, r.en ?? r.bn)
    let a = has.get(low(r.a)) ?? []
    if (r.type === 'pair') {
      for (const x of a) for (const y of has.get(low(r.b)) ?? []) if (x !== y && (fresh(x) || fresh(y))) say([x, y])
      continue
    }
    if (r.type === 'allergy') a = allergies.includes(low(r.a)) ? (has.get(low(r.b)) ?? []) : []
    for (const n of a.filter(fresh)) {
      const age = health.ageMonths ?? null
      const limits = r.limits ?? {}
      const hit = r.type === 'allergy' || (r.type === 'pregnancy' && !!health.pregnant) || (r.type === 'lactation' && !!health.lactating)
        || (r.type === 'age' && age !== null && age >= (limits.from ?? 0) && age < (limits.under ?? 100000))
        || (r.type === 'max_dose' && mgPerDay(drugs[n], low(r.a)) > (limits.mg ?? Infinity))
      if (hit) say([n])
    }
  }
  return [...found.values()].sort((x, y) => x.level - y.level || (x.rule < y.rule ? -1 : x.rule > y.rule ? 1 : 0))
}

function mgPerDay(drug: Drug, ingredient: string) {
  for (const one of drug.ingredients) {
    const m = low(one.name) === ingredient ? /^([\d.]+)\s*(mcg|mg|g)\b/i.exec((one.strength ?? '').trim()) : null
    if (m) return Number(m[1]) * { mcg: 0.001, mg: 1, g: 1000 }[m[2].toLowerCase() as 'mg']! * (drug.perDay ?? 0)
  }
  return 0
}
