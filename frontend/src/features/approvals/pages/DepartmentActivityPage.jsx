import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { ChevronDown, Users } from 'lucide-react'
import EmptyState from '@/components/common/EmptyState'
import ErrorState from '@/components/common/ErrorState'
import { inputClass } from '@/components/common/FieldShell'
import { usePageTitle } from '@/hooks/usePageTitle'
import { PATHS } from '@/lib/constants'
import { cn } from '@/lib/utils'
import { useCompanyStore } from '@/stores/useCompanyStore'
import { AuditTrailView } from '@/features/supervisor'
import { exportDepartmentActivity, getDepartmentActivityEntry, listDepartmentActivity, listMyDepartments } from '../api'
import { reviewPath } from '../utils'

/**
 * DEPARTMENT ACTIVITY (/officer/activity?department=, code-first 2026-11-29; departments are officer teams):
 * the audit log of ONE of my departments, read-only, open to every officer on its team. Everything about that
 * department: its vouchers and decisions, cheques, budgets and proposals, reports, forecasts, and the Admin's changes
 * to the team. Same screen as the Supervisor's Audit trail (AuditTrailView): dates, search, filters, entry panel with
 * the tamper check, Export log. The picker switches between my departments; with none, an empty state says why.
 */
export default function DepartmentActivityPage() {
  usePageTitle('Department activity')
  const [params, setParams] = useSearchParams()
  const companyId = useCompanyStore((s) => s.activeCompanyId)
  const [state, setState] = useState({ key: null, status: 'loading', departments: [], error: null })
  const [attempt, setAttempt] = useState(0)
  const key = `${companyId}|${attempt}`

  useEffect(() => {
    let alive = true
    listMyDepartments()
      .then((departments) => alive && setState({ key, status: 'success', departments, error: null }))
      .catch((error) => alive && setState({ key, status: 'error', departments: [], error }))
    return () => {
      alive = false
    }
  }, [key])

  const status = state.key === key ? state.status : 'loading'
  const departments = state.departments
  const chosen = departments.find((d) => String(d.id) === params.get('department')) ?? departments[0] ?? null

  if (status === 'loading') {
    return (
      <div className="mx-auto w-full max-w-[1200px] px-4 py-6 sm:px-7">
        <div role="status" aria-label="Loading your departments" className="h-[420px] animate-pulse rounded-xl bg-muted/60" />
      </div>
    )
  }
  if (status === 'error') {
    return (
      <div className="mx-auto w-full max-w-[1200px] px-4 py-6 sm:px-7">
        <div className="rounded-xl border bg-card">
          <ErrorState
            title="Couldn't load your departments"
            message={state.error.message}
            requestId={state.error.requestId}
            onRetry={() => setAttempt((n) => n + 1)}
          />
        </div>
      </div>
    )
  }
  if (!chosen) {
    return (
      <div className="mx-auto flex w-full max-w-[1200px] flex-col gap-[18px] px-4 py-6 sm:px-7">
        <h1 className="text-page-title">Department activity</h1>
        <div className="rounded-xl border bg-card">
          <EmptyState
            icon={Users}
            title="You’re not in a department yet"
            description="Each department’s officers can read everything that happens in it. Ask your company’s Admin to add you to one."
          />
        </div>
      </div>
    )
  }

  const picker = (
    <div className="relative">
      <label htmlFor="act-department" className="sr-only">
        Department
      </label>
      <select
        id="act-department"
        value={chosen.id}
        // a new department starts with fresh filters
        onChange={(e) => setParams({ department: e.target.value }, { replace: true })}
        className={cn(inputClass, 'text-body-strong h-[38px] w-auto appearance-none pr-8')}
      >
        {departments.map((d) => (
          <option key={d.id} value={d.id}>
            {d.name}
            {d.is_active ? '' : ' (inactive)'}
          </option>
        ))}
      </select>
      <ChevronDown
        className="pointer-events-none absolute top-1/2 right-2.5 size-4 -translate-y-1/2 text-muted-foreground"
        aria-hidden="true"
      />
    </div>
  )

  const team = chosen.members.length ? `Team: ${chosen.members.join(', ')}` : 'No active officers'
  return (
    <AuditTrailView
      key={chosen.id}
      title={`${chosen.name} activity`}
      subtitle={`Everything that happens in ${chosen.name}, read-only · ${team}${chosen.head ? ` · Head: ${chosen.head}` : ''}`}
      scope={chosen.id}
      list={(filters) => listDepartmentActivity(chosen.id, filters)}
      exportLog={(filters) => exportDepartmentActivity(chosen.id, filters)}
      getEntry={(id) => getDepartmentActivityEntry(chosen.id, id)}
      linkFor={(e) =>
        !e.link
          ? null
          : e.link.kind === 'voucher'
            ? { to: reviewPath(e.link.id), label: 'Open voucher' }
            : { to: `${PATHS.OFFICER_BUDGETS}/${chosen.id}`, label: 'Open budget' }
      }
      headerExtra={picker}
      emptyText={`Vouchers, decisions, budgets and team changes of ${chosen.name} appear here as they happen.`}
    />
  )
}
