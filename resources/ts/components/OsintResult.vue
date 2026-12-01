<script lang="ts" setup>
// One lookup's result, drawn the same way wherever it appears: in the console when
// it has just run, and inside a case afterwards.
defineProps<{ kind: string, result: any }>()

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
</script>

<template>
  <div>
  <!-- Domain result -->
  <template v-if="result && (kind === 'domain' || kind === 'email')">
    <VAlert
      :type="result.risk.verdict === 'clean' ? 'success' : (result.risk.verdict === 'malicious' ? 'error' : 'warning')"
      variant="tonal"
      class="mb-4"
    >
      <div class="d-flex align-center">
        <div>
          <div class="font-weight-medium text-capitalize">{{ result.risk.verdict }} — risk {{ result.risk.score }}/100</div>
          <div class="text-caption">{{ result.risk.reasons.join(' · ') || 'No strong signals' }}</div>
        </div>
      </div>
    </VAlert>

    <VCard class="mb-4">
      <VCardItem>
        <VCardTitle class="text-body-1">
          What this is
          <span class="ce-mono text-medium-emphasis ms-2">{{ result.email?.address ?? result.host }}</span>
        </VCardTitle>
      </VCardItem>
      <VCardText>
        <ul class="osint-facts">
          <li v-if="result.email?.role_account">Shared role mailbox, not a named person.</li>
          <li v-if="result.email?.plus_tag">The address carries a "+" tag — a variation of another mailbox.</li>
          <li v-for="line in result.profile" :key="line">{{ line }}</li>
        </ul>
      </VCardText>
    </VCard>

    <VRow>
      <VCol cols="12" md="4">
        <VCard height="100%">
          <VCardItem><VCardTitle class="text-body-1">WHOIS</VCardTitle></VCardItem>
          <VCardText>
            <div class="osint-kv"><span>Registrar</span><span>{{ result.whois.registrar ?? '—' }}</span></div>
            <div class="osint-kv"><span>Created</span><span :class="{ 'text-error': result.whois.created_days !== null && result.whois.created_days <= 30 }">{{ day(result.whois.created) }}<span v-if="result.whois.created_days !== null" class="text-medium-emphasis"> · {{ age(result.whois.created_days) }}</span></span></div>
            <div class="osint-kv"><span>Updated</span><span>{{ day(result.whois.updated) }}</span></div>
            <div class="osint-kv"><span>Expires</span><span>{{ day(result.whois.expires) }}</span></div>
            <div class="osint-kv"><span>Registrant</span><span>{{ result.whois.registrant_org ?? result.whois.registrant_name ?? '—' }}<VChip v-if="result.whois.privacy" size="x-small" color="secondary" variant="tonal" class="ms-1">hidden</VChip></span></div>
            <div class="osint-kv"><span>Status</span><span class="ce-mono">{{ result.whois.status?.join(', ') || '—' }}</span></div>
            <div class="osint-kv"><span>Name servers</span><span class="ce-mono">{{ result.whois.nameservers?.join(', ') || '—' }}</span></div>
          </VCardText>
        </VCard>
      </VCol>
      <VCol cols="12" md="4">
        <VCard height="100%">
          <VCardItem><VCardTitle class="text-body-1">Mail</VCardTitle></VCardItem>
          <VCardText>
            <div class="osint-kv"><span>Received by</span><span>{{ result.mail.provider ?? (result.mail.mx?.[0] || '—') }}</span></div>
            <div class="osint-kv"><span>Type</span><span>{{ mailKind[result.mail.kind] ?? result.mail.kind }}</span></div>
            <div class="osint-kv"><span>SPF</span><span class="ce-mono">{{ result.mail.spf ?? 'none' }}</span></div>
            <div class="osint-kv"><span>DMARC</span><span>{{ result.mail.dmarc ? `policy ${result.mail.dmarc_policy ?? 'unreadable'}` : 'none' }}</span></div>
            <div class="osint-kv"><span>Lists</span><span>
              <VChip v-if="result.mail.disposable" size="x-small" color="error" variant="tonal">disposable</VChip>
              <VChip v-if="result.mail.free" size="x-small" color="secondary" variant="tonal">free provider</VChip>
              <span v-if="!result.mail.disposable && !result.mail.free">not on the disposable list</span>
            </span></div>
          </VCardText>
        </VCard>
      </VCol>
      <VCol cols="12" md="4">
        <VCard height="100%">
          <VCardItem><VCardTitle class="text-body-1">Web presence</VCardTitle></VCardItem>
          <VCardText>
            <div class="osint-kv"><span>Website address</span><span>{{ result.web.has_address ? 'yes' : 'none' }}</span></div>
            <div class="osint-kv"><span>Certificates issued</span><span>{{ result.web.ct_certificates ?? 'could not check' }}</span></div>
            <div class="osint-kv"><span>First archived</span><span>{{ result.web.first_archived ?? (result.web.present === null ? 'could not check' : 'never') }}</span></div>
            <div class="osint-kv"><span>Live certificate</span><span>{{ result.tls.has_cert ? (result.tls.issuer ?? 'yes') : 'none' }}</span></div>
          </VCardText>
        </VCard>
      </VCol>
      <VCol cols="12" md="6">
        <VCard height="100%">
          <VCardItem><VCardTitle class="text-body-1">DNS</VCardTitle></VCardItem>
          <VCardText>
            <div class="osint-kv"><span>A</span><span class="ce-mono">{{ result.dns.a?.join(', ') || '—' }}</span></div>
            <div class="osint-kv"><span>MX</span><span class="ce-mono">{{ result.dns.mx?.join(', ') || '—' }}</span></div>
            <div class="osint-kv"><span>NS</span><span class="ce-mono">{{ result.dns.ns?.join(', ') || '—' }}</span></div>
            <div class="osint-kv"><span>TXT</span><span class="ce-mono text-truncate d-inline-block" style="max-width: 60%">{{ result.dns.txt?.join(' ') || '—' }}</span></div>
          </VCardText>
        </VCard>
      </VCol>
      <VCol cols="12" md="6">
        <VCard height="100%">
          <VCardItem><VCardTitle class="text-body-1">Hosting</VCardTitle></VCardItem>
          <VCardText>
            <template v-if="result.ip_enrichment?.configured">
              <div class="osint-kv"><span>IP</span><span class="ce-mono">{{ result.ip_enrichment.ip }}</span></div>
              <div class="osint-kv"><span>ASN</span><span>AS{{ result.ip_enrichment.asn }} · {{ result.ip_enrichment.org }}</span></div>
              <div class="osint-kv"><span>Geo</span><span>{{ result.ip_enrichment.city }}, {{ result.ip_enrichment.country }}</span></div>
              <div class="osint-kv"><span>Flags</span><span>
                <VChip v-if="result.ip_enrichment.is_threat" size="x-small" color="error">threat</VChip>
                <VChip v-if="result.ip_enrichment.is_proxy" size="x-small" color="warning">proxy</VChip>
                <VChip v-if="result.ip_enrichment.is_tor" size="x-small" color="warning">tor</VChip>
                <span v-if="!result.ip_enrichment.is_threat && !result.ip_enrichment.is_proxy">—</span>
              </span></div>
            </template>
            <div v-else class="text-caption text-medium-emphasis">
              <span v-if="result.ip_enrichment && !result.ip_enrichment.configured">
                Add an ipdata key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink> to enrich the host IP.
              </span>
              <span v-else>No host IP resolved for this domain (no A record).</span>
            </div>
          </VCardText>
        </VCard>
      </VCol>
      <VCol cols="12">
        <VCard>
          <VCardItem><VCardTitle class="text-body-1">Subdomains · {{ result.subdomains.length }}</VCardTitle></VCardItem>
          <VCardText>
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
          </VCardText>
        </VCard>
      </VCol>
    </VRow>
  </template>

  <!-- Email header result -->
  <template v-if="result && kind === 'headers'">
    <VAlert
      :type="result.risk.verdict === 'clean' ? 'success' : (result.risk.verdict === 'malicious' ? 'error' : 'warning')"
      variant="tonal"
      class="mb-4"
    >
      <div class="font-weight-medium text-capitalize">{{ result.risk.verdict }} — risk {{ result.risk.score }}/100</div>
      <div class="text-caption">From {{ result.summary.from.address ?? 'unknown sender' }}</div>
    </VAlert>

    <VCard class="mb-4">
      <VCardItem><VCardTitle class="text-body-1">Findings</VCardTitle></VCardItem>
      <VCardText>
        <div v-if="!result.findings.length" class="text-caption text-medium-emphasis">Nothing unusual in these headers.</div>
        <div v-for="(f, i) in result.findings" :key="i" class="osint-finding">
          <VChip size="x-small" variant="tonal" :color="sevColor[f.severity]">{{ f.severity }}</VChip>
          <span>{{ f.text }}</span>
        </div>
      </VCardText>
    </VCard>

    <VRow>
      <VCol cols="12" md="6">
        <VCard height="100%">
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
      </VCol>
      <VCol cols="12" md="6">
        <VCard class="mb-4">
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
        <VCard>
          <VCardItem><VCardTitle class="text-body-1">Origin, checked now</VCardTitle></VCardItem>
          <VCardText>
            <div v-if="!result.origin" class="text-caption text-medium-emphasis">No public originating IP in these headers.</div>
            <template v-else>
              <div class="osint-kv"><span>IP</span><span class="ce-mono">{{ result.origin.ip }}</span></div>
              <div class="osint-kv"><span>Reverse DNS</span><span class="ce-mono">{{ result.origin.reverse_dns ?? 'none' }}</span></div>
              <template v-if="result.origin.configured && !result.origin.error">
                <div class="osint-kv"><span>Network</span><span>{{ result.origin.asn }} · {{ result.origin.org }}</span></div>
                <div class="osint-kv"><span>Location</span><span>{{ [result.origin.city, result.origin.country].filter(Boolean).join(', ') || '—' }}</span></div>
                <div class="osint-kv"><span>Flags</span><span>
                  <VChip v-if="result.origin.is_threat" size="x-small" color="error" variant="tonal">threat</VChip>
                  <VChip v-if="result.origin.is_proxy" size="x-small" color="warning" variant="tonal">proxy</VChip>
                  <VChip v-if="result.origin.is_vpn" size="x-small" color="warning" variant="tonal">vpn</VChip>
                  <VChip v-if="result.origin.is_tor" size="x-small" color="warning" variant="tonal">tor</VChip>
                  <span v-if="!result.origin.is_threat && !result.origin.is_proxy && !result.origin.is_vpn && !result.origin.is_tor">none</span>
                </span></div>
              </template>
              <div v-else class="text-caption text-medium-emphasis mt-1">
                <span v-if="!result.origin.configured">Add an ipdata key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink> for network, location and threat flags.</span>
                <span v-else>IP details could not be fetched ({{ result.origin.error }}).</span>
              </div>
            </template>
          </VCardText>
        </VCard>
      </VCol>
      <VCol cols="12">
        <VCard>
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
      </VCol>
      <VCol v-if="result.mail_servers?.length" cols="12">
      <VCard>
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
    </VCol>
    <VCol v-if="result.sender_domain" cols="12">
        <VCard>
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
      </VCol>
    <VCol v-if="result.raw" cols="12">
      <VExpansionPanels>
        <VExpansionPanel title="Original headers">
          <VExpansionPanelText><pre class="osint-raw">{{ result.raw }}</pre></VExpansionPanelText>
        </VExpansionPanel>
      </VExpansionPanels>
    </VCol>
    </VRow>
  </template>

  <!-- IP result -->
  <VCard v-if="result && kind === 'ip'">
    <VCardText>
      <div v-if="!result.configured" class="text-medium-emphasis">
        Add an ipdata key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink> to run IP lookups.
      </div>
      <template v-else>
        <div class="osint-kv"><span>IP</span><span class="ce-mono">{{ result.ip }}</span></div>
        <div class="osint-kv"><span>ASN</span><span>AS{{ result.asn }} · {{ result.org }}</span></div>
        <div class="osint-kv"><span>Geo</span><span>{{ result.city }}, {{ result.country }}</span></div>
        <div class="osint-kv"><span>Flags</span><span>
          <VChip v-if="result.is_threat" size="x-small" color="error">threat</VChip>
          <VChip v-if="result.is_proxy" size="x-small" color="warning">proxy</VChip>
          <VChip v-if="result.is_vpn" size="x-small" color="warning">vpn</VChip>
          <VChip v-if="result.is_tor" size="x-small" color="warning">tor</VChip>
        </span></div>
      </template>
    </VCardText>
  </VCard>

  <!-- Phone result -->
  <VCard v-if="result && kind === 'phone'">
    <VCardText>
      <div v-if="!result.configured" class="text-medium-emphasis">
        Add a reverse-phone provider key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink>.
      </div>
      <template v-else>
        <VAlert :type="result.verdict === 'clean' ? 'success' : (result.verdict === 'malicious' ? 'error' : 'warning')" variant="tonal" density="compact" class="mb-3">
          <span class="text-capitalize">{{ result.verdict }}</span> — fraud score {{ result.fraud_score }}
        </VAlert>
        <div class="osint-kv"><span>Line type</span><span :class="{ 'text-error': result.is_voip }">{{ result.line_type }}{{ result.is_voip ? ' (VoIP)' : '' }}</span></div>
        <div class="osint-kv"><span>Carrier</span><span>{{ result.carrier ?? '—' }}</span></div>
        <div class="osint-kv"><span>Region</span><span>{{ result.region }} {{ result.country }}</span></div>
        <div class="osint-kv"><span>Recent abuse</span><span :class="{ 'text-error': result.recent_abuse }">{{ result.recent_abuse ? 'yes' : 'no' }}</span></div>
      </template>
    </VCardText>
  </VCard>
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
.osint-raw { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 12px; line-height: 1.5; white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; }
</style>
