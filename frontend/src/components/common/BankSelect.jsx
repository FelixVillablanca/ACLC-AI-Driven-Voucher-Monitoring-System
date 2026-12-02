import { ChevronDown } from 'lucide-react'
import { inputClass } from '@/components/common/FieldShell'
import { isListedBank } from '@/lib/banks'
import { cn } from '@/lib/utils'

/**
 * The bank dropdown (user decision 2026-11-29): every bank field picks from the company's bank list, kept by its
 * Admin (Configuration → Categories → Banks). Used by the voucher form, the payee form and the cheque dialog.
 *
 *   banks    [{ id, name, code }] from the API (form-options.banks, payees meta.counts.banks, GET /banks)
 *   current  the field's value now: a bank typed before the list existed (or deleted by the Admin since) still
 *            shows, marked "(not in the list)", so an old record can be saved unchanged; the server accepts it
 *            only while it isn't changed.
 * Everything else (id, register('bank_name') or value / onChange, disabled, aria-*) goes onto the <select>.
 * With an empty list it only offers "No banks yet" (it stays enabled: react-hook-form drops disabled fields);
 * put `bankHint(banks, current)` from lib/banks under the field.
 */
export default function BankSelect({ banks = [], current = '', className, ...props }) {
  const legacy = current && !isListedBank(banks, current) ? current : null
  const empty = banks.length === 0 && !legacy

  return (
    <div className="relative">
      <select {...props} className={cn(inputClass, className, 'appearance-none pr-9')}>
        <option value="">{empty ? 'No banks yet' : 'Choose a bank…'}</option>
        {legacy && <option value={legacy}>{legacy} (not in the list)</option>}
        {banks.map((b) => (
          <option key={b.id} value={b.name}>
            {b.code ? `${b.name} (${b.code})` : b.name}
          </option>
        ))}
      </select>
      <ChevronDown
        className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground"
        aria-hidden="true"
      />
    </div>
  )
}
