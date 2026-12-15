<script lang="ts" setup>
// The Help Desk email check result: the verdict and its action on top, the details in
// tabs below so nothing important is more than one click away.
const props = defineProps<{ check: any, sent: string, sentMojo: string | null }>()
const emit = defineEmits<{ (e: 'send'): void }>()

const line: Record<string, string> = {
  dangerous: 'Do not act on this email.',
  suspicious: 'Be careful with this email.',
  incomplete: 'The headers are incomplete, so this email could not be checked.',
  safe: 'Nothing wrong was found in how this email was sent.',
}

const reasons = computed(() => props.check.reasons ?? [])
const red = computed(() => reasons.value.filter((x: any) => x.severity === 'critical'))
const warn = computed(() => reasons.value.filter((x: any) => x.severity === 'warning'))
const info = computed(() => reasons.value.filter((x: any) => x.severity === 'info'))

const stats = computed(() => [
  { label: 'red flags', value: red.value.length, tone: red.value.length ? 'bad' : undefined },
  { label: 'warnings', value: warn.value.length, tone: warn.value.length ? 'warn' : undefined },
  { label: 'passed', value: (props.check.facts ?? []).filter((f: any) => !f.flag).length, tone: 'ok' },
] as any)

const senderLabels = ['Claims to be', 'Really sent by', 'Replies go to', 'Sender checks']
const domainTone = (v: string) => (['malicious', 'unregistered'].includes(v) ? 'bad' : (v === 'suspicious' ? 'warn' : null))
const serverBad = (m: any) => m.cve_exploited || m.cve_critical || m.end_of_support

function domainAge(days: number | null) {
  if (days === null || days === undefined)
    return ''
  if (days < 60)
    return `registered ${days} days ago`
  if (days < 730)
    return `registered ${Math.round(days / 30)} months ago`

  return `registered ${Math.floor(days / 365)} years ago`
}

const tab = ref('summary')
watch(() => props.check, () => { tab.value = 'summary' })
</script>

<template>
  <div class="ecr">
    <VerdictBanner
      :verdict="check.verdict"
      :score="check.verdict === 'incomplete' ? null : check.score"
      :title="line[check.verdict]"
      :subtitle="`From ${check.message.from ?? 'unknown sender'}${check.message.subject ? ` · ${check.message.subject}` : ''}`"
      :stats="stats"
    >
      <div v-if="sent" class="sent">Sent as <b>{{ sent }}</b><span v-if="sentMojo"> · Mojo {{ sentMojo }}</span></div>
      <VBtn
        v-else
        size="large"
        :color="check.verdict === 'safe' ? undefined : 'primary'"
        :variant="check.verdict === 'safe' ? 'outlined' : 'flat'"
        @click="emit('send')"
      >
        Send to security
      </VBtn>
    </VerdictBanner>

    <VTabs v-model="tab" class="res-tabs" density="comfortable">
      <VTab value="summary">Summary</VTab>
      <VTab value="sender">Sender</VTab>
      <VTab value="path">Servers &amp; path</VTab>
      <VTab value="all">All findings · {{ reasons.length }}</VTab>
    </VTabs>

    <div v-if="tab === 'summary'" class="res-body">
      <div>
        <div class="res-h">What to do</div>
        <ol class="res-steps"><li v-for="a in check.advice" :key="a">{{ a }}</li></ol>
        <div v-if="sent" class="sent mt-3">
          Sent to security as <b>{{ sent }}</b><span v-if="sentMojo"> for Mojo ticket <b>{{ sentMojo }}</b></span>. Give that number to anyone who asks about this email.
        </div>
        <div class="res-h">Red flags</div>
        <div v-for="(r, i) in red" :key="`r${i}`" class="res-flag res-flag--bad">{{ r.text }}</div>
        <div v-if="!red.length" class="res-muted">None.</div>
        <template v-if="warn.length">
          <div class="res-h">Warnings</div>
          <div v-for="(r, i) in warn" :key="`w${i}`" class="res-flag res-flag--warn">{{ r.text }}</div>
        </template>
      </div>
      <div>
        <div class="res-h">Key facts</div>
        <div v-for="f in check.facts" :key="f.label" class="res-kf" :class="f.flag && `res-kf--${f.flag}`">
          <span class="res-kf__l">{{ f.label }}</span>
          <span><span class="res-kf__v">{{ f.value }}</span><div v-if="f.note" class="res-kf__n">{{ f.note }}</div></span>
        </div>
        <div v-if="check.message.date" class="res-kf">
          <span class="res-kf__l">Date</span>
          <span class="res-kf__v res-kf__v--plain">{{ check.message.date }}</span>
        </div>
      </div>
    </div>

    <div v-else-if="tab === 'sender'" class="res-body">
      <div>
        <div class="res-h">Who sent it</div>
        <div v-for="f in check.facts.filter((x: any) => senderLabels.includes(x.label))" :key="f.label" class="res-kf" :class="f.flag && `res-kf--${f.flag}`">
          <span class="res-kf__l">{{ f.label }}</span>
          <span><span class="res-kf__v">{{ f.value }}</span><div v-if="f.note" class="res-kf__n">{{ f.note }}</div></span>
        </div>
      </div>
      <div>
        <div class="res-h">Domains checked just now</div>
        <div v-for="d in check.domains" :key="d.role + d.domain" class="res-kf" :class="domainTone(d.verdict) && `res-kf--${domainTone(d.verdict)}`">
          <span class="res-kf__l">{{ d.role }}</span>
          <span>
            <span class="res-kf__v">{{ d.domain }} · {{ d.verdict }}</span>
            <div class="res-kf__n">{{ [domainAge(d.created_days), d.note].filter(Boolean).join(' · ') || 'No details available.' }}</div>
          </span>
        </div>
        <div v-if="!check.domains.length" class="res-muted">No domain could be read from these headers.</div>
      </div>
    </div>

    <div v-else-if="tab === 'path'" class="res-body">
      <div>
        <div class="res-h">Mail servers that handled it</div>
        <div v-for="(m, i) in check.mail_servers" :key="i" class="res-kf" :class="serverBad(m) && 'res-kf--bad'">
          <span class="res-kf__l">{{ m.software }}</span>
          <span>
            <span class="res-kf__v">{{ m.version ?? 'version not shown' }}<span v-if="m.cve_state === 'vulnerable'"> · {{ m.cve_total }} CVEs<span v-if="m.cve_exploited">, {{ m.cve_exploited }} exploited</span><span v-else-if="m.cve_critical">, {{ m.cve_critical }} critical</span></span></span>
            <div class="res-kf__n">
              <span v-if="m.host">{{ m.host }}</span>
              <span v-if="m.cve_state === 'none_listed'"> · no CVEs listed</span>
              <span v-else-if="m.kind === 'hosted service'"> · hosted service, patched by the provider</span>
              <span v-if="m.end_of_support"> · support ended {{ m.end_of_support }}</span>
              <span v-if="m.top_cves?.length"> · {{ m.top_cves.map((c: any) => `${c.id}${c.exploited ? ' (exploited)' : ''}`).join(', ') }}</span>
              <span v-else-if="m.cve_note"> · {{ m.cve_note }}</span>
            </div>
          </span>
        </div>
        <div v-if="!check.mail_servers?.length" class="res-muted">The headers do not name the mail software.</div>
        <div v-else class="res-muted mt-2">Read from the Received lines and checked against the NVD vulnerability database now. A listed CVE may already be patched on that server.</div>
      </div>
      <div>
        <div class="res-h">Addresses on the path</div>
        <div v-for="ip in check.ips" :key="ip.ip" class="res-kf" :class="ip.flags.length && 'res-kf--bad'">
          <span class="res-kf__l">{{ ip.role }}</span>
          <span>
            <span class="res-kf__v">{{ ip.ip }}</span>
            <div class="res-kf__n">
              {{ ip.owner ?? 'Owner unknown' }} ·
              {{ ip.flags.length ? ip.flags.join(', ') : (ip.flags_checked ? 'no threat flags' : 'threat flags not checked') }}
            </div>
          </span>
        </div>
        <div v-if="!check.ips.length" class="res-muted">No address could be read from these headers.</div>
      </div>
    </div>

    <div v-else class="res-body res-body--one">
      <div v-if="!reasons.length" class="res-muted">Nothing unusual was found in how this message was sent.</div>
      <div v-for="(r, i) in [...red, ...warn, ...info]" :key="i" class="res-flag" :class="r.severity === 'critical' ? 'res-flag--bad' : (r.severity === 'warning' ? 'res-flag--warn' : '')">{{ r.text }}</div>
    </div>
  </div>
</template>

<style scoped>
.sent { font-size: 13.5px; padding: 8px 12px; border-inline-start: 3px solid rgb(var(--v-theme-success)); background: rgba(var(--v-theme-success), 0.08); }
</style>
