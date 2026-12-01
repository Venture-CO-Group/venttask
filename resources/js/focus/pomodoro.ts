import type { FocusPhase } from '@/time/api'

/**
 * M6.4 U7 (Figma 142:22586, dev note 2): the Pomodoro — focus 25 / break 5, a long break (15) after
 * every N focus rounds (4); all adjustable in the timer's popover (M6.10). Pure: the page feeds it the clock.
 */
export interface PomodoroSettings {
  focus: number
  short: number
  long: number
  rounds: number
  /** M6.10 (Figma 155:26096): book focus rounds to the task, a sound at a round's end, auto-start. */
  log?: boolean
  sound?: boolean
  auto_start?: boolean
}

export const DEFAULT_POMODORO: PomodoroSettings = { focus: 25, short: 5, long: 15, rounds: 4, log: true, sound: true, auto_start: false }

export interface PomodoroState {
  phase: FocusPhase
  /** The focus round (1 … rounds) this phase belongs to. */
  round: number
  running: boolean
  /** Seconds left at `at` (ms, the server's clock as the client sees it). */
  leftSeconds: number
  at: number
}

export function phaseSeconds(phase: FocusPhase, settings: PomodoroSettings): number {
  return (phase === 'focus' ? settings.focus : phase === 'short' ? settings.short : settings.long) * 60
}

export function initialState(settings: PomodoroSettings, now: number): PomodoroState {
  return { phase: 'focus', round: 1, running: false, leftSeconds: phaseSeconds('focus', settings), at: now }
}

/** Seconds left now. */
export function remaining(state: PomodoroState, now: number): number {
  return state.running ? Math.max(0, state.leftSeconds - (now - state.at) / 1000) : state.leftSeconds
}

/** The phase after this one (it keeps running): focus → short break, or a long one after the last round; a break → the next focus. */
export function nextPhase(state: PomodoroState, settings: PomodoroSettings, now: number, skipBreak = false): PomodoroState {
  if (state.phase === 'focus') {
    if (skipBreak) return { phase: 'focus', round: state.round >= settings.rounds ? 1 : state.round + 1, running: state.running, leftSeconds: phaseSeconds('focus', settings), at: now }
    const phase: FocusPhase = state.round >= settings.rounds ? 'long' : 'short'
    return { phase, round: state.round, running: state.running, leftSeconds: phaseSeconds(phase, settings), at: now }
  }
  const round = state.phase === 'long' ? 1 : Math.min(settings.rounds, state.round + 1)
  return { phase: 'focus', round, running: state.running, leftSeconds: phaseSeconds('focus', settings), at: now }
}

/** Pause or resume: the seconds left are frozen at the moment of the pause. */
export function toggleRunning(state: PomodoroState, now: number): PomodoroState {
  return { ...state, running: !state.running, leftSeconds: Math.round(remaining(state, now)), at: now }
}

/** How far the ring has gone (0 … 1). */
export function progress(state: PomodoroState, settings: PomodoroSettings, now: number): number {
  const total = phaseSeconds(state.phase, settings)
  return total <= 0 ? 0 : Math.min(1, Math.max(0, 1 - remaining(state, now) / total))
}
