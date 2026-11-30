/**
 * M6.8 G1: the official Google Picker (rendered by Google, Figma 146:24601 dev note 1). Its loader is
 * fetched from apis.google.com only now — when someone links from Drive on a server where Drive is
 * live (the CSP allows Google's origins only then, only on workspace pages). With drive.file the app
 * gets access to exactly the items picked (setAppId). Answers the picked ids; [] when cancelled.
 */
import type { PickerGrant } from './api'

interface PickerDoc {
  id: string
}
interface PickerResponse {
  action: string
  docs?: PickerDoc[]
}
interface PickerNamespace {
  Action: { PICKED: string; CANCEL: string }
  Feature: { MULTISELECT_ENABLED: string }
  ViewId: { DOCS: string }
  DocsView: new (viewId?: string) => { setIncludeFolders(v: boolean): unknown; setSelectFolderEnabled(v: boolean): unknown }
  PickerBuilder: new () => PickerBuilder
}
interface PickerBuilder {
  addView(view: unknown): PickerBuilder
  enableFeature(feature: string): PickerBuilder
  setMaxItems(n: number): PickerBuilder
  setOAuthToken(token: string): PickerBuilder
  setDeveloperKey(key: string): PickerBuilder
  setAppId(id: string): PickerBuilder
  setLocale(locale: string): PickerBuilder
  setCallback(cb: (data: PickerResponse) => void): PickerBuilder
  build(): { setVisible(v: boolean): void }
}
declare global {
  interface Window {
    gapi?: { load(name: string, cb: () => void): void }
    google?: { picker?: PickerNamespace }
  }
}

const LOADER = 'https://apis.google.com/js/api.js'
let loading: Promise<PickerNamespace> | null = null

function loadPicker(): Promise<PickerNamespace> {
  if (window.google?.picker) return Promise.resolve(window.google.picker)
  loading ??= new Promise<void>((resolve, reject) => {
    if (window.gapi) return resolve()
    const script = document.createElement('script')
    script.src = LOADER
    script.async = true
    script.onload = () => resolve()
    script.onerror = () => reject(new Error('picker loader'))
    document.head.appendChild(script)
  })
    .then(() => new Promise<PickerNamespace>((resolve, reject) => {
      if (!window.gapi) return reject(new Error('gapi missing'))
      window.gapi.load('picker', () => (window.google?.picker ? resolve(window.google.picker) : reject(new Error('picker missing'))))
    }))
    .catch((error: unknown) => {
      loading = null
      throw error
    })
  return loading
}

export async function pickFromDrive(grant: PickerGrant, locale: string): Promise<string[]> {
  const picker = await loadPicker()
  return new Promise((resolve) => {
    const view = new picker.DocsView(picker.ViewId.DOCS)
    view.setIncludeFolders(true)
    view.setSelectFolderEnabled(true)
    new picker.PickerBuilder()
      .addView(view)
      .enableFeature(picker.Feature.MULTISELECT_ENABLED)
      .setMaxItems(grant.max_items)
      .setOAuthToken(grant.access_token)
      .setDeveloperKey(grant.api_key)
      .setAppId(grant.app_id)
      .setLocale(locale)
      .setCallback((data) => {
        if (data.action === picker.Action.PICKED) resolve((data.docs ?? []).map((d) => d.id).filter((id) => typeof id === 'string'))
        else if (data.action === picker.Action.CANCEL) resolve([])
      })
      .build()
      .setVisible(true)
  })
}
