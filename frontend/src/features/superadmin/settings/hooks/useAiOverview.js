import { useCallback, useEffect, useState } from 'react'
import { getAiOverview } from '../api'

const POLL_MS = 10_000 // while a retrain runs, look again every 10 s (a background request: not "activity")

/** The Super Admin's AI overview: { status: loading|success|error, data, error, reload, replace } */
export function useAiOverview() {
  const [state, setState] = useState({ status: 'loading', data: null, error: null })

  const load = useCallback(
    (background = false) =>
      getAiOverview({ background })
        .then((data) => setState({ status: 'success', data, error: null }))
        .catch((error) => setState((prev) => (background && prev.data ? prev : { status: 'error', data: null, error }))),
    [],
  )

  useEffect(() => {
    load()
  }, [load])

  const running = state.data?.retrain?.running
  useEffect(() => {
    if (!running) return
    const timer = setInterval(() => load(true), POLL_MS)
    return () => clearInterval(timer)
  }, [running, load])

  const reload = useCallback(() => {
    setState({ status: 'loading', data: null, error: null })
    return load()
  }, [load])

  const replace = useCallback((data) => setState({ status: 'success', data, error: null }), [])

  return { ...state, reload, replace }
}
