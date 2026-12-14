/**
 * The last response a list page received, kept for the life of the tab.
 *
 * List pages held their rows in component state, so every visit started empty and
 * showed a spinner until the fetch came back — even when the same list had been on
 * screen seconds earlier. A page now paints what it last had and refreshes behind it.
 *
 * Two limits keep that honest for a monitoring tool. An entry older than MAX_AGE_MS is
 * not reused, so a tab left alone never repaints a reading from an hour ago. And the
 * caller keeps its loading indicator on until the fresh fetch lands, so rows shown
 * from here are visibly "refreshing", never presented as current.
 */
const MAX_AGE_MS = 5 * 60 * 1000

const entries = new Map<string, { at: number; value: unknown }>()

export function lastKnown<T>(key: string): T | undefined {
  const entry = entries.get(key)
  if (!entry || Date.now() - entry.at > MAX_AGE_MS)
    return undefined

  return entry.value as T
}

export function rememberLast<T>(key: string, value: T): T {
  entries.set(key, { at: Date.now(), value })

  return value
}
