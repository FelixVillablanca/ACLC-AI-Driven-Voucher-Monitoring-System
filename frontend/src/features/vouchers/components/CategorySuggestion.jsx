import { useEffect, useMemo, useState } from 'react'
import { Check, Loader2, Sparkles } from 'lucide-react'
import { useDebounce } from '@/hooks/useDebounce'
import { cn } from '@/lib/utils'
import { suggestCategory } from '../api'

const MIN_TEXT = 8 // same as the server (SuggestCategory::MIN_TEXT)
const WAIT_MS = 700 // ask once the clerk pauses typing

/**
 * Automatic Classification (Phase 5, 2026-11-30): under the Category select, the category the company's ML
 * model (TF-IDF + Naive Bayes, trained on its confirmed vouchers) suggests for what's typed: payee, description,
 * purpose and line items. Advisory: "Use it" fills the select, the clerk can always pick something else.
 * Quiet when there's nothing useful to say (too little text, not sure, no model set up).
 */
export default function CategorySuggestion({ payeeName, description, purpose, lines, categoryId, categories, onUse }) {
  const words = useMemo(
    () => ({
      payee_name: payeeName ?? '',
      description: description ?? '',
      purpose: purpose ?? '',
      line_items: (lines ?? []).map((l) => ({ description: l?.description ?? '' })),
    }),
    [payeeName, description, purpose, lines],
  )
  const key = JSON.stringify(words)
  const debouncedKey = useDebounce(key, WAIT_MS)
  const enoughText =
    [words.payee_name, words.description, words.purpose, ...words.line_items.map((l) => l.description)].join(' ').trim().length >= MIN_TEXT

  // the latest answer and which words it was for; "loading" = the words changed since (worked out, not stored)
  const [state, setState] = useState({ answer: null, forKey: null })

  useEffect(() => {
    if (!enoughText) return
    const controller = new AbortController()
    suggestCategory(JSON.parse(debouncedKey), { signal: controller.signal })
      .then((answer) => setState({ answer, forKey: debouncedKey }))
      .catch((e) => {
        if (controller.signal.aborted || e?.name === 'CanceledError') return
        setState({ answer: { status: 'unavailable' }, forKey: debouncedKey })
      })
    return () => controller.abort()
  }, [debouncedKey, enoughText])

  if (!enoughText) return null

  const { answer } = state
  const loading = state.forKey !== key
  if (loading && !answer) {
    return (
      <Line tone="muted">
        <Loader2 className="size-3.5 animate-spin" aria-hidden="true" /> AI is reading the details…
      </Line>
    )
  }
  if (!answer) return null

  switch (answer.status) {
    case 'suggested': {
      const listed = categories.some((c) => c.id === answer.category.id)
      if (!listed) return null
      if (Number(categoryId) === answer.category.id) {
        return (
          <Line tone="success">
            <Check className="size-3.5" aria-hidden="true" /> Matches the AI suggestion ({answer.confidence}% sure)
          </Line>
        )
      }
      return (
        <Line tone="primary" busy={loading}>
          <Sparkles className="size-3.5 shrink-0" aria-hidden="true" />
          <span className="min-w-0">
            AI suggests <span className="font-semibold">{answer.category.name}</span> · {answer.confidence}% sure
          </span>
          <button
            type="button"
            onClick={() => onUse(answer.category.id)}
            className="ml-auto shrink-0 rounded-md px-1.5 py-0.5 font-semibold text-primary hover:bg-primary-soft focus-visible:outline-2 focus-visible:outline-primary"
          >
            Use it
          </button>
        </Line>
      )
    }
    case 'low_confidence':
      return <Line tone="muted">AI isn’t sure about the category yet. Adding line items helps.</Line>
    case 'not_trained':
      return <Line tone="muted">AI suggestions start once your company has enough reviewed vouchers to learn from.</Line>
    case 'unavailable':
      return <Line tone="muted">AI suggestions aren’t available right now. Choose the category yourself.</Line>
    default:
      return null // no_match, not_configured: nothing useful to say
  }
}

function Line({ tone, busy, children }) {
  return (
    <p
      role="status"
      aria-live="polite"
      className={cn(
        'text-caption flex items-center gap-1.5 rounded-md',
        tone === 'primary' && 'bg-primary-faint px-2 py-1 text-foreground ring-1 ring-primary-soft',
        tone === 'success' && 'text-success',
        tone === 'muted' && 'text-muted-foreground',
        busy && 'opacity-70',
      )}
    >
      {children}
    </p>
  )
}
