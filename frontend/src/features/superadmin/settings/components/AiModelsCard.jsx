import { useState } from 'react'
import { BrainCircuit, Loader2, RefreshCw } from 'lucide-react'
import toast from 'react-hot-toast'
import ErrorState from '@/components/common/ErrorState'
import LoadingState from '@/components/common/LoadingState'
import Pill from '@/components/common/Pill'
import { normalizeApiError } from '@/lib/apiError'
import { formatDate, plural } from '@/lib/formatters'
import { cn } from '@/lib/utils'
import { retrainAiModels } from '../api'
import SettingsCard from './SettingsCard'

const SERVICE = {
  ok: { tone: 'success', text: 'Online' },
  danger: { tone: 'danger', text: 'Down' },
  not_configured: { tone: 'neutral', text: 'Not set up' },
}

/**
 * AI models (Phase 5, 2026-11-30; Framer BfnusLHkd health tiles + "Retrain now"). Real numbers only, counts
 * only (no money): the ML service, how many companies have trained models, the last 30 days' checks, checks still
 * waiting, and each company's two models. "Retrain now" trains both models of every company in the background;
 * the Super Admin gets a bell notice when it's done. Nothing here is saved with "Save changes".
 */
export default function AiModelsCard({ ai }) {
  const [busy, setBusy] = useState(false)

  const retrain = async () => {
    setBusy(true)
    try {
      ai.replace(await retrainAiModels())
      toast.success('Retraining started. You’ll get a notice when it’s done.')
    } catch (e) {
      toast.error(normalizeApiError(e).message)
    } finally {
      setBusy(false)
    }
  }

  const d = ai.data
  const running = d?.retrain?.running
  const canRetrain = d && d.service.status !== 'not_configured' && !running

  return (
    <SettingsCard
      id="ai-models"
      icon={BrainCircuit}
      tone="primary"
      title="AI models"
      caption="Each company has its own two models, learned from its own vouchers: category suggestions and anomaly detection. They learn again every night at 02:30."
      aside={
        <button
          type="button"
          onClick={retrain}
          disabled={!canRetrain || busy}
          title={d?.service.status === 'not_configured' ? 'The ML service isn’t set up on this server' : undefined}
          className="text-body-strong inline-flex h-[34px] shrink-0 items-center gap-1.5 rounded-lg border bg-card px-3 outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-60"
        >
          {busy || running ? (
            <Loader2 className="size-4 animate-spin" aria-hidden="true" />
          ) : (
            <RefreshCw className="size-4" aria-hidden="true" />
          )}
          {running ? 'Retraining…' : 'Retrain now'}
        </button>
      }
    >
      {ai.status === 'loading' && <LoadingState label="Loading the AI models…" className="py-8" />}
      {ai.status === 'error' && (
        <ErrorState
          title="Couldn’t load the AI models"
          message={normalizeApiError(ai.error).message}
          onRetry={ai.reload}
          className="py-6"
        />
      )}
      {ai.status === 'success' && <Body d={d} />}
    </SettingsCard>
  )
}

function Body({ d }) {
  const service = SERVICE[d.service.status] ?? SERVICE.not_configured
  const { checks, models } = d
  const flaggedPct = checks.total ? Math.round((checks.flagged / checks.total) * 1000) / 10 : null

  return (
    <div className="flex flex-col gap-4 px-5 pb-5">
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Tile label="ML service" value={<Pill tone={service.tone}>{service.text}</Pill>}>
          {d.service.latency_ms != null && d.service.status === 'ok' ? `Answers in ~${d.service.latency_ms} ms` : 'Checked every minute'}
        </Tile>
        <Tile label="Models trained" value={`${models.anomaly_trained + models.classifier_trained} of ${models.companies * 2}`}>
          {models.last_trained_at ? `Last trained ${formatDate(models.last_trained_at, 'MMM d, h:mm a')}` : 'Not trained yet'}
        </Tile>
        <Tile label={`Flagged, last ${checks.days} days`} value={flaggedPct == null ? '—' : `${flaggedPct}%`}>
          {checks.total
            ? `${checks.flagged} of ${plural(checks.total, 'checked voucher', 'checked vouchers')} · ${checks.by_model} by the AI model`
            : 'No vouchers checked yet'}
        </Tile>
        <Tile label="Checks waiting" value={String(d.pending)} warn={d.pending > 0}>
          {d.pending > 0 ? 'Submitted over 5 min ago, not checked yet' : 'Every submitted voucher is checked'}
        </Tile>
      </div>

      {d.retrain?.requested_at && (
        <p className="text-caption">
          Last “Retrain now”: {formatDate(d.retrain.requested_at, 'MMM d, h:mm a')} by {d.retrain.requested_by}
          {d.retrain.running
            ? ' · running'
            : d.retrain.result
              ? ` · ${d.retrain.result.trained} trained, ${d.retrain.result.not_enough_data} waiting for more vouchers, ${d.retrain.result.failed} failed`
              : ''}
        </p>
      )}

      {models.by_company.length === 0 ? (
        <p className="text-caption rounded-lg bg-muted px-3 py-2.5">There are no active companies yet.</p>
      ) : (
        <div className="overflow-x-auto rounded-lg border">
          <table className="w-full min-w-[520px] text-left">
            <caption className="sr-only">AI models by company</caption>
            <thead className="border-b bg-muted">
              <tr className="text-table-head text-muted-foreground">
                <th className="px-3 py-2 font-semibold">Company</th>
                <th className="px-3 py-2 font-semibold">Category suggestions</th>
                <th className="px-3 py-2 font-semibold">Anomaly detection</th>
              </tr>
            </thead>
            <tbody>
              {models.by_company.map((c) => (
                <tr key={c.id} className="border-b last:border-b-0">
                  <td className="text-body-strong px-3 py-2.5">{c.name}</td>
                  <td className="px-3 py-2.5">
                    <ModelStatus s={c.classifier} trainedText={(s) => `${s.samples} vouchers · ${s.accuracy ?? '—'}% right in testing`} />
                  </td>
                  <td className="px-3 py-2.5">
                    <ModelStatus s={c.anomaly} trainedText={(s) => `${s.samples} vouchers`} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}

function ModelStatus({ s, trainedText }) {
  if (!s) return <span className="text-caption">Not trained yet</span>
  if (s.status === 'trained') {
    return (
      <span className="flex flex-col gap-0.5">
        <Pill tone="success" className="self-start">
          Trained
        </Pill>
        <span className="text-caption">{trainedText(s)}</span>
      </span>
    )
  }
  if (s.status === 'failed') {
    return (
      <span className="flex flex-col gap-0.5">
        <Pill tone="danger" className="self-start">
          Training failed
        </Pill>
        <span className="text-caption">{formatDate(s.at, 'MMM d, h:mm a')}: the previous model (if any) keeps working</span>
      </span>
    )
  }
  return (
    <span className="flex flex-col gap-0.5">
      <Pill tone="neutral" className="self-start">
        Learning soon
      </Pill>
      <span className="text-caption">
        {s.usable} of {s.needed} vouchers needed
      </span>
    </span>
  )
}

function Tile({ label, value, warn, children }) {
  return (
    <div className={cn('flex min-w-0 flex-col gap-1 rounded-[10px] border px-3.5 py-3', warn && 'border-warning/40 bg-warning-soft')}>
      <span className="text-caption">{label}</span>
      <span className="text-card-title">{value}</span>
      <span className="text-caption">{children}</span>
    </div>
  )
}
