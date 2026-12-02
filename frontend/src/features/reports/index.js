// PUBLIC API of the reports feature (Accounting Officer financial reports, 2026-11-27).
// Code outside this folder imports ONLY from here. The Supervisor's Financial reports (2026-11-27) reuse the labels.
export { changeText, reportPath, SIGNOFF_STATUS, SUMMARY_STATUS, TYPE_LABEL } from './utils'
// the form, reused by the Supervisor's "Generate company report" (companyWide, 2026-11-29)
export { default as GenerateReportModal } from './components/GenerateReportModal'
