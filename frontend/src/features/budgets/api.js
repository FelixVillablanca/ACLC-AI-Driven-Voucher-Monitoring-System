import { apiClient } from '@/lib/apiClient'

/**
 * The Accounting Officer's yearly department budgets (2026-11-27). Company = the one in the switcher.
 * Money goes both ways as text ("1600000.00"), never as a float.
 * Since 2026-11-29 an officer sees only their own departments, and every new budget / change is a PROPOSAL a
 * Supervisor approves (the server answers 202): nothing below changes a budget by itself.
 */

/** Overview (Framer AwnFnuBYJ): { fiscal_year, label, years, period, summary, rows[{department, budget, proposal, can_propose}], can_allocate } */
export async function getBudgets(year, { signal } = {}) {
  const { data } = await apiClient.get('/officer/budgets', { params: year ? { year } : {}, signal })
  return data.data
}

/** One department (Framer kpJmhDxKE): numbers, monthly spend, categories, pending request, history. */
export async function getDepartmentBudget(departmentId, year, { signal } = {}) {
  const { data } = await apiClient.get(`/officer/budgets/departments/${departmentId}`, { params: year ? { year } : {}, signal })
  return data.data
}

/** "+ Propose a budget": { department_id, fiscal_year, total_budget, alert_threshold_pct, reason } → 202 { request_id } */
export async function allocateBudget(payload) {
  const { data } = await apiClient.post('/officer/budgets', payload)
  return data.data
}

/** Propose a change (Framer MGf9CXv2s): { total_budget, alert_threshold_pct, reason, was_total, was_alert_pct } → 202 { request_id } */
export async function updateBudget(id, payload) {
  const { data } = await apiClient.patch(`/officer/budgets/${id}`, payload)
  return data.data
}

/** Update a waiting proposal (the department head): { total_budget, alert_threshold_pct, reason, was_requested, was_alert_pct } */
export async function reviseBudgetProposal(requestId, payload) {
  const { data } = await apiClient.patch(`/officer/budgets/requests/${requestId}`, payload)
  return data.data
}

/** Take back a waiting proposal (the department head). */
export async function cancelBudgetRequest(requestId) {
  await apiClient.delete(`/officer/budgets/requests/${requestId}`)
}
