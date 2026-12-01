import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setup } from './public-form'

/** M6.6 E3: the public form page's own script (Figma 145:24047, dev note 2). */
const page = () => {
  document.body.innerHTML = `
    <main><div class="pf-card">
      <div data-failed tabindex="-1" hidden>Something went wrong</div>
      <div data-summary hidden><ul data-summary-list></ul></div>
      <form data-form data-max-files="2" data-max-mb="1">
        <input type="hidden" name="client_key" value="key-0123456789abcdef">
        <input type="hidden" name="started" value="stamp">
        <input type="text" name="website" value="">
        <div data-question="title"><input id="q-title" name="answers[title]" value="New page"><p data-error hidden><span></span></p></div>
        <div data-question="email"><input id="q-email" name="answers[email]" value="bad"><p data-error hidden><span></span></p></div>
        <button type="submit" data-submit>Send</button><p data-progress hidden></p>
      </form>
      <script type="application/json" id="pf-messages">${JSON.stringify({
        errors: { form_answer_email: 'Enter a valid e-mail address.', network: 'Something went wrong.' }, summary: 'Check', sending: 'Sending…',
        uploading: 'Uploading {name}…', remove: 'Remove', uploadFailed: 'Failed', doneTitle: 'Thanks — we got it',
        doneBody: 'Your request is in.', doneReference: 'Reference: {reference}', doneFilesFailed: 'Some files failed.', labels: { title: 'What do you need?', email: 'Your e-mail' },
      })}</script>
    </div></main>`
  setup(document)
}

let answer: Response
beforeEach(() => {
  vi.stubGlobal('fetch', vi.fn(async () => answer))
})
afterEach(() => vi.unstubAllGlobals())

const submit = async () => {
  document.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await new Promise((r) => setTimeout(r, 0))
  await new Promise((r) => setTimeout(r, 0))
}

describe('public form script — E3', () => {
  it('shows the error card on a server error or a dropped connection, keeps the answers, and hides it on the next try (Figma 159:26384)', async () => {
    page()
    answer = new Response('oops', { status: 502 })
    await submit()
    const failed = document.querySelector<HTMLElement>('[data-failed]')!
    expect(failed.hidden).toBe(false)
    expect(document.activeElement).toBe(failed)
    expect((document.getElementById('q-title') as HTMLInputElement).value).toBe('New page')
    vi.mocked(fetch).mockRejectedValueOnce(new TypeError('offline'))
    await submit()
    expect(failed.hidden).toBe(false)
    answer = new Response(JSON.stringify({ data: { reference: 'F-7Q2M9K01', uploads: [], ticket: null } }), { status: 201 })
    await submit()
    expect(document.querySelector('[data-done]')?.textContent).toContain('Your request is in.')
  })

  it('sends the answers as JSON without cookies or referrer, and shows the reference', async () => {
    page()
    answer = new Response(JSON.stringify({ data: { reference: 'F-7Q2M9K01', uploads: [], ticket: null } }), { status: 201 })
    await submit()
    const [, init] = (fetch as unknown as { mock: { calls: [string, RequestInit][] } }).mock.calls[0]!
    expect(init.credentials).toBe('omit')
    expect(init.referrerPolicy).toBe('no-referrer')
    expect(JSON.parse(String(init.body))).toMatchObject({ answers: { title: 'New page', email: 'bad' }, client_key: 'key-0123456789abcdef', website: '', files: [] })
    expect(document.querySelector('[data-done]')?.textContent).toContain('F-7Q2M9K01')
  })

  it('puts errors in the summary on top and at the field, and focuses the first invalid field', async () => {
    page()
    answer = new Response(JSON.stringify({ code: 'validation_failed', errors: { 'answers.email': ['form_answer_email'] } }), { status: 422 })
    await submit()
    expect((document.querySelector('[data-summary]') as HTMLElement).hidden).toBe(false)
    expect(document.querySelector('[data-summary-list]')?.textContent).toContain('Your e-mail: Enter a valid e-mail address.')
    expect(document.getElementById('q-email')?.getAttribute('aria-invalid')).toBe('true')
    expect(document.activeElement?.id).toBe('q-email')
  })
})
