// PUBLIC API of the supervisor feature (Level 2 final approval, 2026-11-27). Code outside imports ONLY from here.
export { default as SupervisorNav } from './components/SupervisorNav'
// the audit trail screen, reused by the officers' department Activity page (2026-11-29)
export { AuditTrailView } from './pages/SupervisorAuditPage'
export { DECISIONS_CHANGED_EVENT, level2Path, shortName } from './utils'
export { recentVouchersForSupport as supervisorVouchersForSupport } from './api'
