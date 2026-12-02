import { Check, Sparkles } from 'lucide-react'
import { cn } from '@/lib/utils'

/**
 * Under "Category" on the reviewers' pages (Phase 5, 2026-11-30): what the company's ML model read from the
 * voucher after it was submitted. Agrees = green check; disagrees = amber "AI would say Travel · 82%", a hint
 * to look again (the category may be wrong), never a block. Nothing when the model had no answer.
 */
export default function AiCategoryNote({ ai, className }) {
  if (!ai?.name) return null
  const sure = ai.confidence != null ? ` · ${ai.confidence}%` : ''
  return ai.matches ? (
    <span
      className={cn('text-caption inline-flex items-center gap-1 text-success', className)}
      title="The AI category model picked the same category"
    >
      <Check className="size-3.5 shrink-0" aria-hidden="true" />
      AI agrees{sure}
    </span>
  ) : (
    <span
      className={cn('text-caption inline-flex min-w-0 items-center gap-1 text-warning', className)}
      title="The AI category model would pick another category: worth a second look"
    >
      <Sparkles className="size-3.5 shrink-0" aria-hidden="true" />
      <span className="truncate">
        AI would say {ai.name}
        {sure}
      </span>
    </span>
  )
}
