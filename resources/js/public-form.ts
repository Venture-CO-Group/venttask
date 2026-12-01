/**
 * M6.6 E3 — the public form page's own script (Figma 145:24047 + dev notes). Not the app bundle:
 * plain DOM, a few kilobytes. Without it the page still posts (no files). With it the answers go as
 * JSON, files go straight to storage through the presigned URLs the answer brings (the bytes never
 * pass through ventTask), each completed with the response's one-time upload ticket; errors land in
 * the summary on top and at each field, and focus moves to the first invalid one.
 */

interface Messages {
  errors: Record<string, string>
  summary: string
  sending: string
  uploading: string
  remove: string
  uploadFailed: string
  doneTitle: string
  doneBody: string
  doneReference: string
  doneFilesFailed: string
  labels: Record<string, string>
}

interface Upload {
  id: string
  url: string
  method: string
  headers: Record<string, string>
}

interface Accepted {
  reference: string
  uploads: Upload[]
  ticket: string | null
}

interface ErrorBody {
  code?: string
  errors?: Record<string, string[]>
}

export function setup(root: Document = document): void {
  const form = root.querySelector<HTMLFormElement>('form[data-form]')
  const source = root.getElementById('pf-messages')
  if (!form || !source) return
  const messages = JSON.parse(source.textContent ?? '{}') as Messages
  const summary = root.querySelector<HTMLElement>('[data-summary]')
  const summaryList = root.querySelector<HTMLElement>('[data-summary-list]')
  const submit = form.querySelector<HTMLButtonElement>('[data-submit]')
  const progress = form.querySelector<HTMLElement>('[data-progress]')
  const maxFiles = Number(form.dataset.maxFiles ?? '5')
  const maxBytes = Number(form.dataset.maxMb ?? '20') * 1024 * 1024
  const picked: File[] = []

  // ---- files: browse or drop, a list with remove buttons --------------------------------------
  const input = form.querySelector<HTMLInputElement>('[data-files]')
  const drop = form.querySelector<HTMLElement>('[data-drop]')
  const list = form.querySelector<HTMLElement>('[data-file-list]')
  const filesError = form.querySelector<HTMLElement>('[data-files-error]')
  const showFilesError = (text: string | null) => {
    if (!filesError) return
    filesError.hidden = text === null
    const span = filesError.querySelector('span')
    if (span) span.textContent = text ?? ''
  }
  const render = () => {
    if (!list) return
    list.replaceChildren(
      ...picked.map((file, index) => {
        const li = root.createElement('li')
        const name = root.createElement('span')
        name.textContent = file.name
        const remove = root.createElement('button')
        remove.type = 'button'
        remove.textContent = '×'
        remove.setAttribute('aria-label', `${messages.remove} ${file.name}`)
        remove.addEventListener('click', () => {
          picked.splice(index, 1)
          render()
        })
        li.append(name, remove)
        return li
      }),
    )
  }
  const add = (files: FileList | null) => {
    showFilesError(null)
    for (const file of Array.from(files ?? [])) {
      if (picked.length >= maxFiles) {
        showFilesError(messages.errors.form_too_many_files ?? '')
        break
      }
      if (file.size > maxBytes || file.size === 0) {
        showFilesError(messages.errors.form_file_too_large ?? '')
        continue
      }
      picked.push(file)
    }
    render()
  }
  input?.addEventListener('change', () => {
    add(input.files)
    input.value = ''
  })
  drop?.addEventListener('dragover', (event) => {
    event.preventDefault()
    drop.classList.add('is-over')
  })
  drop?.addEventListener('dragleave', () => drop.classList.remove('is-over'))
  drop?.addEventListener('drop', (event) => {
    event.preventDefault()
    drop.classList.remove('is-over')
    add(event.dataTransfer?.files ?? null)
  })

  // ---- errors: the summary on top, each field's own line, focus to the first ------------------
  const clearErrors = () => {
    if (summary) summary.hidden = true
    summaryList?.replaceChildren()
    form.querySelectorAll<HTMLElement>('[data-error]').forEach((el) => (el.hidden = true))
    form.querySelectorAll('[aria-invalid]').forEach((el) => el.removeAttribute('aria-invalid'))
  }
  const showErrors = (errors: Record<string, string[]>) => {
    clearErrors()
    let first: HTMLElement | null = null
    for (const [path, codes] of Object.entries(errors)) {
      const code = codes[0] ?? ''
      const text = messages.errors[code] ?? messages.errors.network ?? code
      const key = path.startsWith('answers.') ? path.slice(8) : null
      const li = root.createElement('li')
      if (key) {
        const field = form.querySelector<HTMLElement>(`[data-question="${key}"]`)
        const control = root.getElementById(`q-${key}`)
        const line = field?.querySelector<HTMLElement>('[data-error]')
        if (line) {
          line.hidden = false
          const span = line.querySelector('span')
          if (span) span.textContent = text
        }
        control?.setAttribute('aria-invalid', 'true')
        const link = root.createElement('a')
        link.href = `#q-${key}`
        link.textContent = `${messages.labels[key] ?? ''}: ${text}`
        li.append(link)
        const focusable = control instanceof HTMLFieldSetElement ? control.querySelector<HTMLElement>('input') : control
        first ??= focusable ?? null
      } else {
        li.textContent = text
      }
      summaryList?.append(li)
    }
    if (summary) summary.hidden = false
    ;(first ?? summary)?.focus()
  }
  const showProblem = (code: string) => showErrors({ form: [code] })

  // ---- sending ----------------------------------------------------------------------------------
  const answers = (): Record<string, string | string[]> => {
    const out: Record<string, string | string[]> = {}
    for (const [name, value] of new FormData(form).entries()) {
      const match = /^answers\[([a-z0-9]+)\](\[\])?$/.exec(name)
      if (!match || typeof value !== 'string') continue
      const key = match[1] as string
      if (match[2]) {
        const list = (out[key] as string[] | undefined) ?? []
        list.push(value)
        out[key] = list
      } else {
        out[key] = value
      }
    }
    return out
  }
  const field = (name: string): string => (form.elements.namedItem(name) as HTMLInputElement | null)?.value ?? ''

  const put = (upload: Upload, file: File): Promise<void> =>
    new Promise((resolve, reject) => {
      const xhr = new XMLHttpRequest()
      xhr.open(upload.method, upload.url)
      for (const [name, value] of Object.entries(upload.headers)) xhr.setRequestHeader(name, value)
      xhr.onload = () => (xhr.status >= 200 && xhr.status < 300 ? resolve() : reject(new Error('refused')))
      xhr.onerror = () => reject(new Error('network'))
      xhr.send(file)
    })

  // ---- the server failed or the connection dropped: the error card on top, the answers stay -----
  const failed = root.querySelector<HTMLElement>('[data-failed]')
  const showFailed = (on: boolean) => {
    if (!failed) return
    failed.hidden = !on
    if (on) failed.focus()
  }

  /** The success card (Figma 159:26384) in place of the form; its icon is the page's own (a template). */
  const done = (reference: string, filesFailed: boolean) => {
    const card = root.querySelector<HTMLElement>('.pf-card')
    if (!card) return
    const box = root.createElement('div')
    box.className = 'pf-state pf-done'
    box.dataset.tone = 'success'
    box.setAttribute('role', 'status')
    box.tabIndex = -1
    box.dataset.done = ''
    const icon = root.createElement('span')
    icon.className = 'pf-state__icon'
    icon.setAttribute('aria-hidden', 'true')
    const glyph = root.getElementById('pf-done-icon')
    if (glyph instanceof HTMLTemplateElement) icon.append(glyph.content.cloneNode(true))
    const title = root.createElement('h1')
    title.className = 'pf-state__title'
    title.textContent = messages.doneTitle
    const body = root.createElement('p')
    body.className = 'pf-state__body'
    body.textContent = messages.doneBody
    const ref = root.createElement('p')
    ref.className = 'pf-state__ref'
    ref.textContent = messages.doneReference.replace('{reference}', reference)
    box.append(icon, title, body, ref)
    if (filesFailed) {
      const note = root.createElement('p')
      note.className = 'pf-note'
      note.textContent = messages.doneFilesFailed
      box.append(note)
    }
    card.dataset.state = 'done'
    card.replaceChildren(box)
    box.focus()
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault()
    if (submit?.disabled) return
    clearErrors()
    showFailed(false)
    if (submit) submit.disabled = true
    if (progress) {
      progress.hidden = false
      progress.textContent = messages.sending
    }
    try {
      const response = await fetch(`${window.location.pathname}${window.location.search}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        credentials: 'omit',
        referrerPolicy: 'no-referrer',
        body: JSON.stringify({
          answers: answers(),
          files: picked.map((f) => ({ name: f.name, mime: f.type || 'application/octet-stream', bytes: f.size })),
          client_key: field('client_key'),
          started: field('started'),
          website: field('website'),
        }),
      })
      const body = (await response.json().catch(() => ({}))) as ErrorBody & { data?: Accepted }
      if (response.status >= 500 || (!response.ok && !body.code)) {
        showFailed(true)
        return
      }
      if (!response.ok || !body.data) {
        if (body.errors && Object.keys(body.errors).length) showErrors(body.errors)
        else showProblem(body.code ?? 'network')
        return
      }
      let failed = false
      const accepted = body.data
      for (const [index, upload] of accepted.uploads.entries()) {
        const file = picked[index]
        if (!file || !accepted.ticket) continue
        if (progress) progress.textContent = messages.uploading.replace('{name}', file.name)
        try {
          await put(upload, file)
          const ok = await fetch(`${window.location.pathname.replace(/\/$/, '')}/files/${upload.id}/complete`, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-Upload-Ticket': accepted.ticket },
            credentials: 'omit',
            referrerPolicy: 'no-referrer',
          })
          if (!ok.ok) failed = true
        } catch {
          failed = true
        }
      }
      done(accepted.reference, failed)
    } catch {
      showFailed(true)
    } finally {
      if (submit) submit.disabled = false
      if (progress) progress.hidden = true
    }
  })
}

/** Without the colour-scheme hint the server painted dark: follow the device from here (light theme on). */
export function followTheme(root: Document = document): void {
  const html = root.documentElement
  if (!html.hasAttribute('data-theme-auto') || typeof window.matchMedia !== 'function') return
  html.dataset.theme = window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark'
}

if (typeof document !== 'undefined' && !import.meta.env?.VITEST) {
  followTheme()
  setup()
}
