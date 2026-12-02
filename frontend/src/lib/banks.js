/**
 * Company bank list helpers (2026-11-29): every bank field picks from the list the Admin keeps
 * (Configuration → Categories → Banks). Letter case is ignored, like on the server.
 */

/** Is this bank name on the list? */
export function isListedBank(banks = [], name = '') {
  const n = (name ?? '').trim().toLowerCase()
  return Boolean(n) && banks.some((b) => b.name.toLowerCase() === n)
}

/** The hint under a bank field: why it's empty, or why the current bank must be changed. */
export function bankHint(banks = [], current = '') {
  if (banks.length === 0) return 'No banks yet: ask your Admin to add your company’s banks.'
  if (current && !isListedBank(banks, current))
    return 'This bank isn’t on your company’s list any more. It can stay as it is, or choose one from the list.'
  return undefined
}

/** A saved bank name, only if it's still on the list (so picking a payee never fills in an unlisted bank). */
export function listedBank(banks = [], name = '') {
  const n = (name ?? '').trim().toLowerCase()
  return n ? (banks.find((b) => b.name.toLowerCase() === n)?.name ?? '') : ''
}
