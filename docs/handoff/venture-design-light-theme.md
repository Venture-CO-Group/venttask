# venture-design — világos téma (javaslat, ventTask M6.1 U5)

> Javaslat-tervezet, **nincs PR** a `venture-design` repóban: a világos értékkészlet a család minden appjára
> hatna, ez a tulajdonos döntése (HUMAN-QUEUE **H43**). Dátum: 2026-11-29.

## Forrás

Figma `26 · ventTask` 20. sor, `137:18261` („Light theme — proposal”): a `Venture · Color` gyűjtemény új
**„Light (proposal)”** módja. A dev note szerint: `text/tertiary #626A7D` fehéren ≈ 5,3:1, `accent #3A57E8`
linkekhez és kitöltött gombokhoz, az app-akcentus (`app/task`) világosban `#C79A00` (hogy a glow-line látsszon);
képekre nincs szűrő, a grafikonok a mód `chart/*` tokenjeit használják.

## Mit kér a ventTask a `venture-design`-tól

- `:root[data-theme='light']` (vagy `[data-theme='light']`) blokk a `tokens.css`-ben a „Light (proposal)”
  mód minden színtokenjével (`--vt-bg-*`, `--vt-surface-*`, `--vt-text-*`, `--vt-border-*`, `--vt-accent*`,
  `--vt-status-*`, `--vt-app-*`, `--vt-chart-*`, árnyékok).
- A sötét marad az alap (`:root` és `[data-theme='dark']`).
- WCAG AA mindkét témán (a ventTask `tests/e2e/support/a11y.ts` auditja mindkettőn fut, ha a tokenek megvannak).

## A ventTask oldala (kész, M6.1)

- `html[data-theme]` a szerveren renderelve (nincs villanás), a `theme-color` meta a `--vt-bg-base` tokent követi.
- Téma: Sötét / Rendszer mindig; **Világos csak a `VENTTASK_LIGHT_THEME=true` flaggel** (alapból ki). Kikapcsolt
  flagnél a mentett „light” sötétként jelenik meg, a választás megmarad.
- Saját színtoken a ventTaskban nincs (TILOS); a flag bekapcsolása a tokenek megjelenése után emberi lépés.
