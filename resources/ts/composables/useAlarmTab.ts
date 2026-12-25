import { useAlertsStore } from '@/stores/alerts'
import { useSecurityReportsStore } from '@/stores/securityReports'
import { SEV_CRITICAL } from '@/utils/severity'

// Reflects the active-alarm count in the browser tab (title + a red-dot favicon)
// so a NOC sees trouble even when this tab is in the background.
export function useAlarmTab() {
  const store = useAlertsStore()
  const reports = useSecurityReportsStore()

  function setFavicon(alarmed: boolean, reported = false) {
    const size = 32
    const canvas = document.createElement('canvas')
    canvas.width = size
    canvas.height = size
    const ctx = canvas.getContext('2d')
    if (!ctx)
      return

    // Brand tile with an "N". roundRect is newish — feature-detect and fall back
    // to a plain rect so an older engine can never throw here.
    // Lime ground, dark letter: the next interface's tab icon (see favicon-next.svg),
    // so this drawn icon matches it and is told apart from the released interface.
    ctx.fillStyle = '#b9f03c'
    ctx.beginPath()
    if (typeof ctx.roundRect === 'function')
      ctx.roundRect(0, 0, size, size, 7)
    else
      ctx.rect(0, 0, size, size)
    ctx.fill()
    ctx.fillStyle = '#10140a'
    ctx.font = 'bold 22px sans-serif'
    ctx.textAlign = 'center'
    ctx.textBaseline = 'middle'
    ctx.fillText('N', size / 2, size / 2 + 1)

    // Red alarm dot, top-right, when anything is active.
    if (alarmed) {
      ctx.fillStyle = SEV_CRITICAL
      ctx.beginPath()
      ctx.arc(size - 8, 8, 7, 0, Math.PI * 2)
      ctx.fill()
      ctx.strokeStyle = '#0f172a'
      ctx.lineWidth = 2
      ctx.stroke()
    }

    // Amber square, bottom-left: an email report is waiting for security.
    if (reported) {
      ctx.fillStyle = '#F5A623'
      ctx.fillRect(0, size - 13, 13, 13)
      ctx.strokeStyle = '#0f172a'
      ctx.lineWidth = 2
      ctx.strokeRect(0, size - 13, 13, 13)
    }

    let link = document.querySelector<HTMLLinkElement>('link[rel="icon"]')
    if (!link) {
      link = document.createElement('link')
      link.rel = 'icon'
      document.head.appendChild(link)
    }
    link.type = 'image/png'
    link.href = canvas.toDataURL('image/png')
  }

  const baseTitle = () => {
    const n = store.activeCount
    const r = reports.count

    return `${r > 0 ? `[${r} report${r === 1 ? '' : 's'}] ` : ''}${n > 0 ? `(${n}) ` : ''}Nodus`
  }

  // A new report while the tab is in the background makes the title blink until
  // someone looks: a steady title in a row of tabs is too easy to miss.
  let blink: ReturnType<typeof setInterval> | null = null
  function stopBlink() {
    if (blink) {
      clearInterval(blink)
      blink = null
    }
    document.title = baseTitle()
  }
  watch(() => reports.unseenArrival, (on) => {
    if (!on) {
      stopBlink()

      return
    }
    let flip = false
    blink ??= setInterval(() => {
      flip = !flip
      document.title = flip ? 'NEW EMAIL REPORT' : baseTitle()
    }, 1200)
  })

  watch(
    () => [store.activeCount, reports.count] as const,
    ([n, r]) => {
      if (!blink)
        document.title = baseTitle()
      // Never let a favicon/canvas quirk break the layout that hosts this.
      try {
        setFavicon(n > 0, r > 0)
      }
      catch { /* ignore — cosmetic only */ }
    },
    { immediate: true },
  )
}
