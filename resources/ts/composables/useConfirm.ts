/**
 * "Are you sure?" in the app's own look, in place of the browser's confirm().
 *
 *   if (!await confirmAction(`Delete site "${site.name}"? Its circuits go with it.`))
 *     return
 *
 * The question up to the first "?" is the title, the rest is the explanation, and the
 * first word ("Delete", "Pause", "Release") labels the button, so the button always
 * says what it will do. One dialog serves the whole app: ConfirmHost in App.vue.
 */
export interface ConfirmRequest {
  title: string
  detail: string
  action: string
  danger: boolean
  resolve: (ok: boolean) => void
}

export const confirmRequest = ref<ConfirmRequest | null>(null)

export function confirmAction(message: string, action?: string): Promise<boolean> {
  // A second question while one is open would orphan the first; answer it "no".
  confirmRequest.value?.resolve(false)

  const cut = message.indexOf('?')
  const title = cut === -1 ? message : message.slice(0, cut + 1)
  const detail = cut === -1 ? '' : message.slice(cut + 1).trim()
  const verb = action ?? title.split(' ')[0]

  return new Promise<boolean>(resolve => {
    confirmRequest.value = { title, detail, action: verb, danger: verb === 'Delete', resolve }
  })
}

export function answerConfirm(ok: boolean) {
  confirmRequest.value?.resolve(ok)
  confirmRequest.value = null
}
