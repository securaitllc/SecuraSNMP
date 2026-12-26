<script lang="ts" setup>
// One lookup's result, drawn the same way wherever it appears: in the console when
// it has just run, and inside a case afterwards.
const props = defineProps<{ kind: string, result: any }>()

// Findings read as a decision: the worst first.
const sevRank: Record<string, number> = { critical: 0, warning: 1, info: 2 }
const sortedFindings = computed(() => [...(props.result?.findings ?? [])]
  .sort((a: any, b: any) => (sevRank[a.severity] ?? 3) - (sevRank[b.severity] ?? 3)))

const verdictColor: Record<string, string> = { malicious: 'error', suspicious: 'warning', clean: 'success' }

const mailKind: Record<string, string> = {
  'mailbox': 'Mailbox service',
  'api': 'Email API (read by software)',
  'forwarding': 'Forwarding or alias service',
  'gateway': 'Mail security gateway',
  'self-hosted': 'Own mail server',
  'none': 'Does not receive mail',
}

const sevColor: Record<string, string> = { critical: 'error', warning: 'warning', info: 'secondary' }
const authColor = (v?: string | null) => (v === 'pass' ? 'success' : (v === 'fail' || v === 'softfail' ? 'error' : 'secondary'))

function delay(sec?: number | null) {
  if (sec === null || sec === undefined)
    return '—'
  if (Math.abs(sec) < 90)
    return `${sec} s`

  return `${Math.round(sec / 60)} min`
}

const day = (v?: string | null) => (v ? v.slice(0, 10) : '—')

function age(days?: number | null) {
  if (days === null || days === undefined)
    return ''
  if (days < 60)
    return `${days} days old`
  if (days < 730)
    return `${Math.round(days / 30)} months old`

  return `${Math.floor(days / 365)} years old`
}

// ---- Layout A: verdict header, counters, then tabs.
const tab = ref('summary')
watch(() => props.result, () => { tab.value = 'summary' })

const critical = computed(() => sortedFindings.value.filter((f: any) => f.severity === 'critical'))
const warnings = computed(() => sortedFindings.value.filter((f: any) => f.severity === 'warning'))

const headerStats = computed(() => [
  { label: 'red flags', value: critical.value.length, tone: critical.value.length ? 'bad' : undefined },
  { label: 'warnings', value: warnings.value.length, tone: warnings.value.length ? 'warn' : undefined },
  { label: 'hops', value: props.result?.hops?.length ?? 0 },
] as any)

const ipFlags = (ip: any) => {
  if (!ip)
    return []
  const out = ['threat', 'tor', 'proxy', 'vpn'].filter(k => ip[`is_${k}`])
  const vt = ip.vendors?.state === 'ok' ? ip.vendors : null
  if (vt && vt.malicious + vt.suspicious >= 1)
    out.push(`${vt.malicious + vt.suspicious} security vendor${vt.malicious + vt.suspicious === 1 ? '' : 's'}`)

  return out
}
const domainOf = (a?: string | null) => (a && a.includes('@') ? a.split('@')[1].toLowerCase() : null)

// What a reader needs first from a header check, each marked Problem or Check.
const headerFacts = computed(() => {
  const r = props.result
  if (!r?.summary)
    return []
  const out: { label: string, value: string, flag?: 'bad' | 'warn', note?: string }[] = []
  const from = r.summary.from
  out.push({ label: 'From', value: [from.display, from.address ? `<${from.address}>` : null].filter(Boolean).join(' ') || 'not shown' })
  const reply = r.summary.reply_to?.address
  if (reply)
    out.push({ label: 'Replies go to', value: reply, flag: domainOf(reply) !== domainOf(from.address) ? 'warn' : undefined })
  if (r.summary.return_path?.address)
    out.push({ label: 'Bounce address', value: r.summary.return_path.address })
  const a = r.auth ?? {}
  const failed = [a.spf, a.dkim, a.dmarc].some(v => v === 'fail' || v === 'softfail')
  const missing = [a.spf, a.dkim, a.dmarc].some(v => !v || v === 'none')
  out.push({ label: 'Sender checks', value: `SPF ${a.spf ?? 'none'} · DKIM ${a.dkim ?? 'none'} · DMARC ${a.dmarc ?? 'none'}`, flag: failed ? 'bad' : (missing ? 'warn' : undefined) })
  if (r.origin) {
    const fl = ipFlags(r.origin)
    out.push({ label: 'Sent from', value: `${[r.origin.org, r.origin.country].filter(Boolean).join(', ') || 'unknown network'} (${r.origin.ip})`, flag: fl.length ? 'bad' : undefined, note: fl.length ? `Flagged: ${fl.join(', ')}` : undefined })
  }
  if (r.sender_domain) {
    const v = r.sender_domain.risk?.verdict
    out.push({ label: "Sender's domain", value: `${r.sender_domain.base} · ${v} ${r.sender_domain.risk?.score ?? ''}/100`, flag: v === 'malicious' ? 'bad' : (v === 'suspicious' ? 'warn' : undefined), note: r.sender_domain.whois?.created_days !== null && r.sender_domain.whois?.created_days !== undefined ? `Registered ${age(r.sender_domain.whois.created_days).replace(' old', ' ago')}` : undefined })
  }
  if (r.summary.subject)
    out.push({ label: 'Subject', value: r.summary.subject })
  if (r.summary.date)
    out.push({ label: 'Date', value: r.summary.date })

  return out
})

const domainStats = computed(() => {
  const r = props.result

  return [
    { label: 'warning signs', value: r?.risk?.reasons?.length ?? 0, tone: r?.risk?.reasons?.length ? 'warn' : 'ok' },
    { label: 'subdomains', value: r?.subdomains?.length ?? 0 },
    { label: 'days old', value: r?.whois?.created_days ?? '—', tone: r?.whois?.created_days !== null && r?.whois?.created_days <= 30 ? 'bad' : undefined },
  ] as any
})

const domainFacts = computed(() => {
  const r = props.result
  if (!r?.whois)
    return []
  const ip = r.ip_enrichment
  const fl = ipFlags(ip)

  return [
    { label: 'Registered', value: r.whois.created ? `${day(r.whois.created)} · ${age(r.whois.created_days)}` : (r.whois.registered === false ? 'not registered' : 'unknown'), flag: (r.whois.registered === false || (r.whois.created_days !== null && r.whois.created_days <= 30)) ? 'bad' : (r.whois.created_days !== null && r.whois.created_days < 365 ? 'warn' : undefined) },
    { label: 'Registrar', value: r.whois.registrar ?? '—' },
    { label: 'Registrant', value: r.whois.registrant_org ?? r.whois.registrant_name ?? (r.whois.privacy ? 'hidden' : '—') },
    { label: 'Mail received by', value: `${r.mail.provider ?? (r.mail.mx?.[0] || 'no mail server')} · ${mailKind[r.mail.kind] ?? r.mail.kind}`, flag: r.mail.disposable ? 'bad' : undefined, note: r.mail.disposable ? 'On the disposable-mailbox list.' : (r.mail.free ? 'Free mailbox provider.' : undefined) },
    { label: 'DMARC', value: r.mail.dmarc ? `policy ${r.mail.dmarc_policy ?? 'unreadable'}` : 'none', flag: r.mail.dmarc ? undefined : 'warn' },
    { label: 'Website', value: r.web.has_address ? 'yes' : 'none' },
    { label: 'Certificates issued', value: String(r.web.ct_certificates ?? 'could not check') },
    { label: 'Hosted on', value: ip ? `${[ip.org, ip.country].filter(Boolean).join(', ') || 'unknown'} (${ip.ip})` : 'no address', flag: fl.length ? 'bad' : undefined, note: fl.length ? `Flagged: ${fl.join(', ')}` : undefined },
  ] as { label: string, value: string, flag?: string, note?: string }[]
})

// An IP has no score: the verdict comes from its threat flags and from what security
// vendors say, or says it was not checked. Either source alone can convict: ipdata
// called 103.150.68.124 clean while three vendors flagged it (2026-12-14).
const ipVerdict = computed(() => {
  const r = props.result
  const vt = r?.vendors?.state === 'ok' ? r.vendors : null
  const flagsChecked = r?.flags_checked ?? (r?.configured && !r?.error)
  if (r?.is_threat && flagsChecked || (vt && vt.malicious >= 2))
    return 'malicious'
  if ((flagsChecked && (r.is_tor || r.is_proxy || r.is_vpn)) || (vt && vt.malicious + vt.suspicious >= 1))
    return 'suspicious'

  return flagsChecked || vt ? 'clean' : 'unchecked'
})
</script>

<template>
  <div>
  <!-- Domain / email result -->
  <template v-if="result && (kind === 'domain' || kind === 'email')">
    <VerdictBanner
      :verdict="result.risk.verdict"
      :score="result.risk.score"
      :title="result.email?.address ?? result.host"
      :subtitle="result.profile?.[0]"
      :stats="domainStats"
    />

    <VTabs v-model="tab" class="res-tabs" density="comfortable">
      <VTab value="summary">Summary</VTab>
      <VTab value="registration">Registration</VTab>
      <VTab value="mail">Mail &amp; DNS</VTab>
      <VTab value="web">Web &amp; hosting</VTab>
      <VTab value="subdomains">Subdomains · {{ result.subdomains.length }}</VTab>
    </VTabs>

    <div v-if="tab === 'summary'" class="res-body">
      <div>
        <div class="res-h">Why it scored {{ result.risk.score }}/100</div>
        <div v-for="r in result.risk.reasons" :key="r" class="res-flag" :class="result.risk.verdict === 'malicious' ? 'res-flag--bad' : 'res-flag--warn'">{{ r }}</div>
        <div v-if="!result.risk.reasons.length" class="res-muted">No warning signs.</div>
        <div class="res-h">What this is</div>
        <ul class="osint-facts">
          <li v-if="result.email?.role_account">Shared role mailbox, not a named person.</li>
          <li v-if="result.email?.plus_tag">The address carries a "+" tag — a variation of another mailbox.</li>
          <li v-for="line in result.profile" :key="line">{{ line }}</li>
        </ul>
      </div>
      <div>
        <div class="res-h">Key facts</div>
        <div v-for="f in domainFacts" :key="f.label" class="res-kf" :class="f.flag && `res-kf--${f.flag}`">
          <span class="res-kf__l">{{ f.label }}</span>
          <span><span class="res-kf__v">{{ f.value }}</span><div v-if="f.note" class="res-kf__n">{{ f.note }}</div></span>
        </div>
      </div>
    </div>

    <div v-else-if="tab === 'registration'" class="res-body res-body--one">
      <VCard variant="outlined" class="osint-pane"><VCardText>
            <div class="osint-kv"><span>Registrar</span><span>{{ result.whois.registrar ?? '—' }}</span></div>
            <div class="osint-kv"><span>Created</span><span :class="{ 'text-error': result.whois.created_days !== null && result.whois.created_days <= 30 }">{{ day(result.whois.created) }}<span v-if="result.whois.created_days !== null" class="text-medium-emphasis"> · {{ age(result.whois.created_days) }}</span></span></div>
            <div class="osint-kv"><span>Updated</span><span>{{ day(result.whois.updated) }}</span></div>
            <div class="osint-kv"><span>Expires</span><span>{{ day(result.whois.expires) }}</span></div>
            <div class="osint-kv"><span>Registrant</span><span>{{ result.whois.registrant_org ?? result.whois.registrant_name ?? '—' }}<VChip v-if="result.whois.privacy" size="x-small" color="secondary" variant="tonal" class="ms-1">hidden</VChip></span></div>
            <div class="osint-kv"><span>Status</span><span class="ce-mono">{{ result.whois.status?.join(', ') || '—' }}</span></div>
            <div class="osint-kv"><span>Name servers</span><span class="ce-mono">{{ result.whois.nameservers?.join(', ') || '—' }}</span></div>
</VCardText></VCard>
    </div>

    <div v-else-if="tab === 'mail'" class="res-body">
      <VCard variant="outlined" class="osint-pane"><VCardItem><VCardTitle class="text-body-1">Mail</VCardTitle></VCardItem><VCardText>
            <div class="osint-kv"><span>Received by</span><span>{{ result.mail.provider ?? (result.mail.mx?.[0] || '—') }}</span></div>
            <div class="osint-kv"><span>Type</span><span>{{ mailKind[result.mail.kind] ?? result.mail.kind }}</span></div>
            <div class="osint-kv"><span>SPF</span><span class="ce-mono">{{ result.mail.spf ?? 'none' }}</span></div>
            <div class="osint-kv"><span>DMARC</span><span>{{ result.mail.dmarc ? `policy ${result.mail.dmarc_policy ?? 'unreadable'}` : 'none' }}</span></div>
            <div class="osint-kv"><span>Lists</span><span>
              <VChip v-if="result.mail.disposable" size="x-small" color="error" variant="tonal">disposable</VChip>
              <VChip v-if="result.mail.free" size="x-small" color="secondary" variant="tonal">free provider</VChip>
              <span v-if="!result.mail.disposable && !result.mail.free">not on the disposable list</span>
            </span></div>
</VCardText></VCard>
      <VCard variant="outlined" class="osint-pane"><VCardItem><VCardTitle class="text-body-1">DNS</VCardTitle></VCardItem><VCardText>
            <div class="osint-kv"><span>A</span><span class="ce-mono">{{ result.dns.a?.join(', ') || '—' }}</span></div>
            <div class="osint-kv"><span>MX</span><span class="ce-mono">{{ result.dns.mx?.join(', ') || '—' }}</span></div>
            <div class="osint-kv"><span>NS</span><span class="ce-mono">{{ result.dns.ns?.join(', ') || '—' }}</span></div>
            <div class="osint-kv"><span>TXT</span><span class="ce-mono text-truncate d-inline-block" style="max-width: 60%">{{ result.dns.txt?.join(' ') || '—' }}</span></div>
</VCardText></VCard>
    </div>

    <div v-else-if="tab === 'web'" class="res-body">
      <VCard variant="outlined" class="osint-pane"><VCardItem><VCardTitle class="text-body-1">Web presence</VCardTitle></VCardItem><VCardText>
            <div class="osint-kv"><span>Website address</span><span>{{ result.web.has_address ? 'yes' : 'none' }}</span></div>
            <div class="osint-kv"><span>Certificates issued</span><span>{{ result.web.ct_certificates ?? 'could not check' }}</span></div>
            <div class="osint-kv"><span>First archived</span><span>{{ result.web.first_archived ?? (result.web.present === null ? 'could not check' : 'never') }}</span></div>
</VCardText></VCard>
      <VCard variant="outlined" class="osint-pane"><VCardItem><VCardTitle class="text-body-1">Hosting</VCardTitle></VCardItem><VCardText>
            <OsintIpDetails v-if="result.ip_enrichment" :ip="result.ip_enrichment" />
            <div v-else class="text-caption text-medium-emphasis">No host IP resolved for this domain (no A record).</div>
</VCardText></VCard>
    </div>

    <div v-else class="res-body res-body--one">
      <VCard variant="outlined" class="osint-pane"><VCardText>
            <div v-if="!result.subdomains.length" class="d-flex align-center flex-wrap ga-2 mb-1">
              <span class="text-caption text-medium-emphasis">None found via CT/passive sources.</span>
              <VChip
                v-for="(status, src) in (result.sub_sources || {})"
                :key="src"
                size="x-small"
                :color="String(status).startsWith('ok') ? 'success' : 'warning'"
                variant="tonal"
              >{{ src }}: {{ status }}</VChip>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <VChip v-for="s in result.subdomains" :key="s.name" size="small" variant="tonal" class="ce-mono">
                {{ s.name }} <span class="text-medium-emphasis ml-1">· {{ s.source }}</span>
              </VChip>
            </div>
</VCardText></VCard>
    </div>
  </template>

  <!-- Email header result -->
  <template v-if="result && kind === 'headers'">
    <VerdictBanner
      :verdict="result.incomplete ? 'incomplete' : result.risk.verdict"
      :score="result.incomplete ? null : result.risk.score"
      :title="`From ${result.summary.from.address ?? 'unknown sender'}`"
      :subtitle="result.summary.subject ? `Subject: ${result.summary.subject}` : undefined"
      :stats="headerStats"
    />

    <VTabs v-model="tab" class="res-tabs" density="comfortable">
      <VTab value="summary">Summary</VTab>
      <VTab value="sender">Sender</VTab>
      <VTab value="path">Servers &amp; path</VTab>
      <VTab value="all">All findings · {{ result.findings.length }}</VTab>
      <VTab v-if="result.raw" value="raw">Original headers</VTab>
    </VTabs>

    <div v-if="tab === 'summary'" class="res-body">
      <div>
        <div class="res-h">Red flags</div>
        <div v-for="(f, i) in critical" :key="`c${i}`" class="res-flag res-flag--bad">{{ f.text }}</div>
        <div v-if="!critical.length" class="res-muted">None.</div>
        <template v-if="warnings.length">
          <div class="res-h">Warnings</div>
          <div v-for="(f, i) in warnings" :key="`w${i}`" class="res-flag res-flag--warn">{{ f.text }}</div>
        </template>
      </div>
      <div>
        <div class="res-h">Key facts</div>
        <div v-for="f in headerFacts" :key="f.label" class="res-kf" :class="f.flag && `res-kf--${f.flag}`">
          <span class="res-kf__l">{{ f.label }}</span>
          <span><span class="res-kf__v">{{ f.value }}</span><div v-if="f.note" class="res-kf__n">{{ f.note }}</div></span>
        </div>
      </div>
    </div>

    <div v-else-if="tab === 'sender'" class="res-body">
      <div class="d-flex flex-column ga-4">
        <VCard variant="outlined" class="osint-pane">
          <VCardItem><VCardTitle class="text-body-1">Message</VCardTitle></VCardItem>
          <VCardText>
            <div class="osint-kv"><span>From</span><span><span v-if="result.summary.from.display">{{ result.summary.from.display }} · </span><span class="ce-mono">{{ result.summary.from.address ?? '—' }}</span></span></div>
            <div class="osint-kv"><span>Reply-To</span><span class="ce-mono">{{ result.summary.reply_to.address ?? '—' }}</span></div>
            <div class="osint-kv"><span>Bounce address</span><span class="ce-mono">{{ result.summary.return_path.address ?? '—' }}</span></div>
            <div class="osint-kv"><span>To</span><span class="ce-mono">{{ result.summary.to ?? '—' }}</span></div>
            <div class="osint-kv"><span>Subject</span><span>{{ result.summary.subject ?? '—' }}</span></div>
            <div class="osint-kv"><span>Date</span><span>{{ result.summary.date ?? '—' }}</span></div>
            <div class="osint-kv"><span>Message-ID</span><span class="ce-mono">{{ result.summary.message_id ?? '—' }}</span></div>
            <div class="osint-kv"><span>Mail program</span><span>{{ result.summary.mailer ?? '—' }}</span></div>
          </VCardText>
        </VCard>
        <VCard v-if="result.sender_domain" variant="outlined" class="osint-pane">
          <VCardItem>
            <VCardTitle class="text-body-1">
              Sender's domain
              <span class="ce-mono text-medium-emphasis ms-2">{{ result.sender_domain.base }}</span>
              <VChip size="x-small" variant="tonal" class="ms-2 text-capitalize" :color="verdictColor[result.sender_domain.risk.verdict]">
                {{ result.sender_domain.risk.verdict }} · {{ result.sender_domain.risk.score }}/100
              </VChip>
            </VCardTitle>
          </VCardItem>
          <VCardText>
            <ul class="osint-facts">
              <li v-for="line in result.sender_domain.profile" :key="line">{{ line }}</li>
              <li v-if="result.sender_domain.whois.created">Registered {{ day(result.sender_domain.whois.created) }} ({{ age(result.sender_domain.whois.created_days) }}) through {{ result.sender_domain.whois.registrar ?? 'an unknown registrar' }}.</li>
            </ul>
          </VCardText>
        </VCard>
      </div>
      <div class="d-flex flex-column ga-4">
        <VCard variant="outlined" class="osint-pane">
          <VCardItem><VCardTitle class="text-body-1">Authentication</VCardTitle></VCardItem>
          <VCardText>
            <div class="osint-kv"><span>Recorded by</span><span class="ce-mono">{{ result.auth.recorded_by ?? 'not recorded' }}</span></div>
            <div class="osint-kv"><span>SPF</span><span><VChip size="x-small" variant="tonal" :color="authColor(result.auth.spf)">{{ result.auth.spf ?? 'no result' }}</VChip></span></div>
            <div class="osint-kv"><span>DKIM</span><span><VChip size="x-small" variant="tonal" :color="authColor(result.auth.dkim)">{{ result.auth.dkim ?? 'no result' }}</VChip></span></div>
            <div class="osint-kv"><span>DMARC</span><span><VChip size="x-small" variant="tonal" :color="authColor(result.auth.dmarc)">{{ result.auth.dmarc ?? 'no result' }}</VChip></span></div>
            <div v-for="d in result.dkim" :key="d.selector + d.domain" class="osint-kv">
              <span>Signed by</span>
              <span><span class="ce-mono">{{ d.domain }}</span> · key {{ d.key_published ? 'published now' : 'not published now' }}</span>
            </div>
          </VCardText>
        </VCard>
<template v-if="result.related_domains?.length || result.path_ips?.length">
      <VCard variant="outlined" class="osint-pane">
        <VCardItem><VCardTitle class="text-body-1">Other domains and addresses in this message</VCardTitle></VCardItem>
        <VCardText>
          <div v-for="d in (result.related_domains ?? [])" :key="d.role + d.domain" class="osint-server">
            <div class="d-flex align-center flex-wrap ga-2">
              <span class="text-medium-emphasis">{{ d.role }}</span>
              <span class="ce-mono font-weight-medium">{{ d.domain }}</span>
              <VChip v-if="!d.checked" size="x-small" variant="tonal" color="secondary">not checked</VChip>
              <VChip v-else-if="!d.registered" size="x-small" variant="tonal" color="warning">not registered</VChip>
              <VChip v-else size="x-small" variant="tonal" class="text-capitalize" :color="verdictColor[d.risk.verdict]">{{ d.risk.verdict }} · {{ d.risk.score }}/100</VChip>
            </div>
            <div v-if="d.checked && d.registered" class="text-caption text-medium-emphasis mt-1">
              <span v-if="d.created">Registered {{ day(d.created) }} ({{ age(d.created_days) }}) through {{ d.registrar ?? 'an unknown registrar' }}. </span>
              <span>{{ (d.profile ?? []).join(' ') }}</span>
            </div>
          </div>
          <div v-for="p in (result.path_ips ?? [])" :key="p.ip" class="osint-server">
            <div class="text-medium-emphasis mb-1">Hop {{ p.hop }}</div>
            <OsintIpDetails :ip="p" />
          </div>
        </VCardText>
      </VCard>
</template>
      </div>
    </div>

    <div v-else-if="tab === 'path'" class="res-body res-body--one">
      <div class="d-flex flex-column ga-4">
        <VCard variant="outlined" class="osint-pane">
          <VCardItem><VCardTitle class="text-body-1">Origin, checked now</VCardTitle></VCardItem>
          <VCardText>
            <div v-if="!result.origin" class="text-caption text-medium-emphasis">No public originating IP in these headers.</div>
            <OsintIpDetails v-else :ip="result.origin" />
          </VCardText>
        </VCard>
        <VCard variant="outlined" class="osint-pane">
          <VCardItem><VCardTitle class="text-body-1">Path · {{ result.hops.length }} hops, first to last</VCardTitle></VCardItem>
          <VCardText>
            <VTable density="compact" class="osint-hops">
              <thead>
                <tr><th>#</th><th>From</th><th>IP</th><th>Received by</th><th>Protocol</th><th>Time (UTC)</th><th>Wait</th></tr>
              </thead>
              <tbody>
                <tr v-for="(h, i) in result.hops" :key="i">
                  <td>{{ i + 1 }}</td>
                  <td class="ce-mono">{{ h.from ?? '—' }}</td>
                  <td class="ce-mono">{{ h.ip ?? '—' }}</td>
                  <td class="ce-mono">{{ h.by ?? '—' }}</td>
                  <td>{{ h.with ?? '—' }}</td>
                  <td class="text-no-wrap">{{ h.time ? h.time.slice(0, 19).replace('T', ' ') : '—' }}</td>
                  <td class="text-no-wrap">{{ i === 0 ? '—' : delay(h.delay) }}</td>
                </tr>
              </tbody>
            </VTable>
          </VCardText>
        </VCard>
<template v-if="result.mail_servers?.length">
      <VCard variant="outlined" class="osint-pane">
        <VCardItem>
          <VCardTitle class="text-body-1">Mail servers on the path · {{ result.mail_servers.length }}</VCardTitle>
        </VCardItem>
        <VCardText>
          <div v-for="(m, i) in result.mail_servers" :key="i" class="osint-server">
            <div class="d-flex align-center flex-wrap ga-2">
              <span class="font-weight-medium">{{ m.software }}</span>
              <span v-if="m.version" class="ce-mono">{{ m.version }}</span>
              <span v-else class="text-medium-emphasis">version not shown</span>
              <VChip size="x-small" variant="tonal" color="secondary">{{ m.kind }}</VChip>
              <VChip v-if="m.cve?.state === 'vulnerable'" size="x-small" variant="tonal" :color="m.cve.exploited || m.cve.critical ? 'error' : 'warning'">
                {{ m.cve.total }} CVEs<span v-if="m.cve.exploited"> · {{ m.cve.exploited }} exploited</span><span v-else-if="m.cve.critical"> · {{ m.cve.critical }} critical</span>
              </VChip>
              <VChip v-else-if="m.cve?.state === 'none_listed'" size="x-small" variant="tonal" color="success">no CVEs listed</VChip>
              <VChip v-else size="x-small" variant="tonal" color="secondary">CVEs not checked</VChip>
              <VChip v-if="m.end_of_support" size="x-small" variant="tonal" color="warning">support ended {{ m.end_of_support }}</VChip>
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              Hop {{ m.hop }}<span v-if="m.host"> · <span class="ce-mono">{{ m.host }}</span></span>
              <span v-if="m.cve?.note"> · {{ m.cve.note }}</span>
            </div>
            <div v-if="m.cve_scope" class="text-caption text-medium-emphasis">{{ m.cve_scope }}</div>
            <VTable v-if="m.cve?.top?.length" density="compact" class="osint-hops mt-2">
              <thead><tr><th>CVE</th><th>Score</th><th>Published</th><th>Summary</th></tr></thead>
              <tbody>
                <tr v-for="c in m.cve.top" :key="c.id">
                  <td class="text-no-wrap">
                    <a :href="`https://nvd.nist.gov/vuln/detail/${c.id}`" target="_blank" rel="noopener noreferrer" class="ce-mono">{{ c.id }}</a>
                    <VChip v-if="c.exploited" size="x-small" variant="tonal" color="error" class="ms-1">exploited</VChip>
                  </td>
                  <td :class="{ 'text-error': (c.score ?? 0) >= 9 }">{{ c.score ?? '—' }}</td>
                  <td class="text-no-wrap">{{ c.published }}</td>
                  <td class="osint-cve-summary">{{ c.summary }}</td>
                </tr>
              </tbody>
            </VTable>
            <div v-if="m.cve?.total > m.cve?.top?.length" class="text-caption text-medium-emphasis mt-1">
              Showing the {{ m.cve.top.length }} most serious of {{ m.cve.total }}.
            </div>
          </div>
          <div class="text-caption text-medium-emphasis mt-3">
            Read from the Received lines and checked against the NVD database now. Lines added before the message reached your server were written by the sender's side and can be forged. Linux distributions fix old versions without changing the number, so a listed CVE may already be patched.
          </div>
        </VCardText>
      </VCard>
</template>
      </div>
    </div>

    <div v-else-if="tab === 'all'" class="res-body res-body--one">
      <div v-if="!result.findings.length" class="res-muted">Nothing unusual in these headers.</div>
      <div v-for="(f, i) in sortedFindings" :key="i" class="res-flag" :class="f.severity === 'critical' ? 'res-flag--bad' : (f.severity === 'warning' ? 'res-flag--warn' : '')">{{ f.text }}</div>
    </div>

    <div v-else class="res-body res-body--one">
      <pre class="osint-raw">{{ result.raw }}</pre>
    </div>
  </template>

  <!-- IP result -->
  <template v-if="result && kind === 'ip'">
    <VerdictBanner
      :verdict="ipVerdict"
      :score="null"
      :title="result.ip"
      :subtitle="[result.org, result.city, result.country].filter(Boolean).join(' · ') || undefined"
      :stats="[{ label: 'threat flags', value: ipFlags(result).length, tone: ipFlags(result).length ? 'bad' : (ipVerdict === 'unchecked' ? undefined : 'ok') }]"
    />
    <div class="res-body res-body--one">
      <VCard variant="outlined" class="osint-pane"><VCardText><OsintIpDetails :ip="result" /></VCardText></VCard>
    </div>
  </template>

  <!-- Phone result -->
  <template v-if="result && kind === 'phone'">
    <VCard v-if="!result.configured" variant="outlined">
      <VCardText class="text-medium-emphasis">
        Add a reverse-phone provider key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink>.
      </VCardText>
    </VCard>
    <template v-else>
      <VerdictBanner
        :verdict="result.verdict"
        :score="result.fraud_score"
        :title="result.number ?? result.formatted ?? undefined"
        :subtitle="[result.line_type, result.carrier, result.country].filter(Boolean).join(' · ') || undefined"
      />
      <div class="res-body res-body--one">
        <VCard variant="outlined" class="osint-pane"><VCardText>
        <div class="osint-kv"><span>Line type</span><span :class="{ 'text-error': result.is_voip }">{{ result.line_type }}{{ result.is_voip ? ' (VoIP)' : '' }}</span></div>
        <div class="osint-kv"><span>Carrier</span><span>{{ result.carrier ?? '—' }}</span></div>
        <div class="osint-kv"><span>Region</span><span>{{ result.region }} {{ result.country }}</span></div>
        <div class="osint-kv"><span>Recent abuse</span><span :class="{ 'text-error': result.recent_abuse }">{{ result.recent_abuse ? 'yes' : 'no' }}</span></div>
        </VCardText></VCard>
      </div>
    </template>
  </template>
  </div>
</template>

<style scoped>
.osint-kv { display: flex; justify-content: space-between; gap: 12px; padding: 4px 0; font-size: 13px; }
.osint-kv > span:first-child { color: rgba(var(--v-theme-on-surface), 0.6); flex: 0 0 auto; }
.osint-kv > span:last-child { text-align: end; min-width: 0; overflow-wrap: anywhere; }
.osint-finding { display: flex; align-items: flex-start; gap: 10px; padding: 5px 0; font-size: 14px; line-height: 1.5; }
.osint-finding .v-chip { flex: 0 0 auto; margin-block-start: 2px; min-inline-size: 62px; justify-content: center; }
.osint-hops :deep(td), .osint-hops :deep(th) { font-size: 12.5px; }
.osint-hops :deep(td.ce-mono) { overflow-wrap: anywhere; }
.osint-server { padding-block: 10px; border-block-end: 1px solid rgba(var(--v-theme-on-surface), 0.08); }
.osint-server:first-child { padding-block-start: 0; }
.osint-cve-summary { white-space: normal; min-inline-size: 260px; padding-block: 6px !important; line-height: 1.4; }
.osint-facts { margin: 0; padding-inline-start: 18px; font-size: 14px; line-height: 1.7; }
.ce-mono :deep(input), .ce-mono { font-family: 'IBM Plex Mono', ui-monospace, monospace; }
.osint-pane { block-size: 100%; }
.osint-raw { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 12px; line-height: 1.5; white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; }
</style>
