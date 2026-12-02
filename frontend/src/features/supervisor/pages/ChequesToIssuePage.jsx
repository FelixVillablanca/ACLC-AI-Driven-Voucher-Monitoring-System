import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { AnimatePresence } from 'framer-motion'
import { NotebookPen, Search, SearchX, Wallet, X } from 'lucide-react'
import EmptyState from '@/components/common/EmptyState'
import ErrorState from '@/components/common/ErrorState'
import Pill from '@/components/common/Pill'
import { ChequeDialog } from '@/features/cheques'
import { useDebounce } from '@/hooks/useDebounce'
import { usePageTitle } from '@/hooks/usePageTitle'
import { normalizeApiError } from '@/lib/apiError'
import { PATHS } from '@/lib/constants'
import { formatDate, formatMoney, plural } from '@/lib/formatters'
import { cn } from '@/lib/utils'
import { useCompanyStore } from '@/stores/useCompanyStore'
import { listChequesToIssue } from '../api'
import Pager from '../components/Pager'
import { announceDecisionsChanged, level2Path, primaryBtn } from '../utils'

/**
 * CHEQUES TO ISSUE (/supervisor/cheques/to-issue, user decision 2026-11-29). The Supervisor holds the chequebook:
 * every APPROVED cheque voucher without a usable cheque is listed here, oldest approval first. "Enter cheque no."
 * opens the cheque dialog (number from the chequebook, date, bank from the company's list); the cheque is recorded as
 * Issued and the clerk who made the voucher gets a bell notice with the voucher and cheque numbers. A cancelled or
 * stale cheque brings its voucher back here ("Replaces …"). ?search= and ?page= are kept in the address.
 */
export default function ChequesToIssuePage() {
  usePageTitle('Cheques to issue')
  const companyId = useCompanyStore((s) => s.activeCompanyId)
  const [params, setParams] = useSearchParams()
  const page = Math.max(1, Number(params.get('page')) || 1)
  const [typed, setTyped] = useState(params.get('search') ?? '')
  const search = useDebounce(typed.trim(), 350)
  const [attempt, setAttempt] = useState(0)
  const [state, setState] = useState({ key: null, status: 'loading', data: null, error: null })
  const [issuing, setIssuing] = useState(null) // a voucher row

  const key = `${companyId}:${search}:${page}:${attempt}`
  useEffect(() => {
    const ctrl = new AbortController()
    listChequesToIssue({ search: search || undefined, page }, { signal: ctrl.signal })
      .then((data) => setState({ key, status: 'success', data, error: null }))
      .catch((err) => !ctrl.signal.aborted && setState({ key, status: 'error', data: null, error: normalizeApiError(err) }))
    return () => ctrl.abort()
  }, [key, search, page])

  // keep the search in the address (page 1 for a new search)
  useEffect(() => {
    setParams(
      (p) => {
        if ((p.get('search') ?? '') === search) return p
        if (search) p.set('search', search)
        else p.delete('search')
        p.delete('page')
        return p
      },
      { replace: true },
    )
  }, [search, setParams])

  const status = state.key === key ? state.status : 'loading'
  const d = state.key === key ? state.data : null
  const setPage = (n) =>
    setParams((p) => {
      if (n > 1) p.set('page', String(n))
      else p.delete('page')
      return p
    })

  return (
    <div className="mx-auto flex w-full max-w-[1200px] flex-col gap-4 px-4 py-6 sm:px-7">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex min-w-0 flex-col gap-1">
          <h1 className="text-page-title">Cheques to issue</h1>
          <p className="text-body text-muted-foreground">
            Approved vouchers paid by cheque that still need one. Write the cheque, enter its number, and the clerk is told.
          </p>
        </div>
        <Link to={PATHS.SUPERVISOR_CHEQUES} className="text-body-strong text-primary hover:underline">
          Open the cheque register →
        </Link>
      </div>

      <section className="flex flex-col gap-3 rounded-xl border bg-card p-4 sm:p-5">
        <div className="flex flex-wrap items-center justify-between gap-2.5">
          <p className="text-caption">
            {d
              ? d.meta.total === 0
                ? 'Nothing waiting'
                : `${plural(d.meta.total, 'voucher', 'vouchers')} · ${formatMoney(d.meta.total_amount)} in all · oldest approval first`
              : ' '}
          </p>
          <div className="flex h-[38px] w-full items-center gap-2 rounded-lg border bg-card px-3 focus-within:border-primary focus-within:ring-[0.5px] focus-within:ring-primary sm:w-[280px]">
            <Search className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
            <input
              type="search"
              value={typed}
              onChange={(e) => setTyped(e.target.value)}
              maxLength={100}
              placeholder="Voucher no. or payee…"
              aria-label="Search cheques to issue"
              className="text-body min-w-0 flex-1 bg-transparent outline-none placeholder:text-muted-foreground [&::-webkit-search-cancel-button]:hidden"
            />
            {typed && (
              <button
                type="button"
                onClick={() => setTyped('')}
                aria-label="Clear search"
                className="text-muted-foreground hover:text-foreground"
              >
                <X className="size-3.5" aria-hidden="true" />
              </button>
            )}
          </div>
        </div>

        {status === 'loading' && (
          <div role="status" aria-label="Loading" className="flex flex-col">
            {[0, 1, 2].map((i) => (
              <div key={i} className="flex items-center gap-4 border-b py-3.5 last:border-b-0">
                <div className="h-3.5 w-1/5 animate-pulse rounded bg-muted" />
                <div className="h-3 w-1/3 animate-pulse rounded bg-muted" />
                <div className="ml-auto h-8 w-32 animate-pulse rounded bg-muted" />
              </div>
            ))}
          </div>
        )}

        {status === 'error' && (
          <ErrorState
            title="Couldn't load the cheques to issue"
            message={state.error.message}
            requestId={state.error.requestId}
            onRetry={() => setAttempt((n) => n + 1)}
          />
        )}

        {d && d.data.length === 0 && (
          <EmptyState
            icon={search ? SearchX : Wallet}
            title={search ? `Nothing matches “${search}”` : 'No cheques to write'}
            description={
              search
                ? 'Try another voucher number or payee, or clear the search.'
                : 'Every approved cheque voucher has its cheque. New ones appear here after your final approval.'
            }
            className="p-6"
          />
        )}

        {d && d.data.length > 0 && (
          <div className="overflow-x-auto rounded-lg border">
            <table className="w-full min-w-[760px] text-left">
              <thead>
                <tr className="text-table-head border-b bg-muted text-muted-foreground">
                  <th scope="col" className="px-4 py-2.5">
                    Voucher
                  </th>
                  <th scope="col" className="px-3 py-2.5">
                    Payee
                  </th>
                  <th scope="col" className="px-3 py-2.5 text-right">
                    Amount
                  </th>
                  <th scope="col" className="px-3 py-2.5">
                    Approved
                  </th>
                  <th scope="col" className="px-4 py-2.5">
                    <span className="sr-only">Actions</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {d.data.map((v) => (
                  <tr key={v.id} className="border-b last:border-b-0">
                    <td className="px-4 py-3">
                      <Link to={level2Path(v.id)} className="text-body-strong hover:underline">
                        {v.number}
                      </Link>
                      <span className="text-caption block">
                        {[v.department, v.clerk && `by ${v.clerk}`].filter(Boolean).join(' · ') || '—'}
                      </span>
                      {v.replaces && (
                        <Pill tone="warning" className="mt-1">
                          Replaces cheque {v.replaces.cheque_number} ({v.replaces.status === 'stale' ? 'stale' : 'cancelled'}
                          {v.replaces.reason ? `: ${v.replaces.reason}` : ''})
                        </Pill>
                      )}
                    </td>
                    <td className="px-3 py-3">
                      <span className="text-body block">{v.payee_name || '—'}</span>
                      {v.description && <span className="text-caption block max-w-xs truncate">{v.description}</span>}
                    </td>
                    <td className="text-body-strong px-3 py-3 text-right tabular-nums">{formatMoney(v.amount)}</td>
                    <td className="text-caption px-3 py-3">{v.approved_at ? formatDate(v.approved_at, 'MMM d, yyyy') : '—'}</td>
                    <td className="px-4 py-3 text-right">
                      <button type="button" onClick={() => setIssuing(v)} className={cn(primaryBtn, 'ml-auto h-9')}>
                        <NotebookPen className="size-4" aria-hidden="true" /> Enter cheque no.
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {d && d.meta.last_page > 1 && (
          <div className="flex justify-end">
            <Pager page={d.meta.current_page} last={d.meta.last_page} onPage={setPage} />
          </div>
        )}
      </section>

      <AnimatePresence>
        {issuing && (
          <ChequeDialog
            key="issue"
            mode="record"
            voucher={{ id: issuing.id, number: issuing.number, amount: issuing.amount, payee_name: issuing.payee_name }}
            onDone={() => {
              announceDecisionsChanged() // the sidebar count
              setAttempt((n) => n + 1)
            }}
            onClose={() => setIssuing(null)}
          />
        )}
      </AnimatePresence>
    </div>
  )
}
