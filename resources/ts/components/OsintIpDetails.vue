<script lang="ts" setup>
// Who an IP address belongs to, drawn the same way in every result that has one.
defineProps<{ ip: any }>()
</script>

<template>
  <div>
    <div class="ip-kv"><span>IP</span><span class="ip-mono">{{ ip.ip }}</span></div>
    <div v-if="'reverse_dns' in ip" class="ip-kv"><span>Reverse DNS</span><span class="ip-mono">{{ ip.reverse_dns ?? 'none' }}</span></div>
    <template v-if="ip.asn || ip.org">
      <div class="ip-kv"><span>Network</span><span>{{ [ip.asn, ip.org].filter(Boolean).join(' · ') }}</span></div>
      <div class="ip-kv"><span>Location</span><span>{{ [ip.city, ip.country].filter(Boolean).join(', ') || '—' }}</span></div>
      <div v-if="ip.route" class="ip-kv"><span>Route</span><span class="ip-mono">{{ ip.route }}</span></div>
    </template>
    <div class="ip-kv"><span>Threat flags</span><span>
      <template v-if="ip.flags_checked ?? (ip.configured && !ip.error)">
        <VChip v-if="ip.is_threat" size="x-small" color="error" variant="tonal">threat</VChip>
        <VChip v-if="ip.is_proxy" size="x-small" color="warning" variant="tonal">proxy</VChip>
        <VChip v-if="ip.is_vpn" size="x-small" color="warning" variant="tonal">vpn</VChip>
        <VChip v-if="ip.is_tor" size="x-small" color="warning" variant="tonal">tor</VChip>
        <span v-if="!ip.is_threat && !ip.is_proxy && !ip.is_vpn && !ip.is_tor">none</span>
      </template>
      <VChip v-else size="x-small" color="secondary" variant="tonal">not checked</VChip>
    </span></div>
    <!-- What security vendors say (VirusTotal). ipdata can call an address clean that several vendors flag. -->
    <div v-if="ip.vendors" class="ip-kv"><span>Security vendors</span><span>
      <template v-if="ip.vendors.state === 'ok'">
        <VChip v-if="ip.vendors.malicious >= 2" size="x-small" color="error" variant="tonal">{{ ip.vendors.malicious }} of {{ ip.vendors.total }} flag it malicious</VChip>
        <VChip v-else-if="ip.vendors.malicious + ip.vendors.suspicious >= 1" size="x-small" color="warning" variant="tonal">{{ ip.vendors.malicious + ip.vendors.suspicious }} of {{ ip.vendors.total }} flag it</VChip>
        <span v-else>none of {{ ip.vendors.total }} flag it</span>
      </template>
      <VChip v-else size="x-small" color="secondary" variant="tonal">not checked</VChip>
    </span></div>
    <div v-if="ip.vendors && ip.vendors.state !== 'ok'" class="text-caption text-medium-emphasis mt-1">
      <span v-if="ip.vendors.state === 'no_key'">Add a VirusTotal key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink> to see what security vendors say about this address.</span>
      <span v-else>Security vendors not checked: {{ ip.vendors.note ?? 'VirusTotal did not answer' }}</span>
    </div>
    <div v-if="!(ip.flags_checked ?? (ip.configured && !ip.error))" class="text-caption text-medium-emphasis mt-1">
      <span v-if="ip.error">Threat flags unavailable: {{ ip.error }}. Fix the key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink>.</span>
      <span v-else>Add an ipdata key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink> for threat, proxy and VPN flags.</span>
      <span v-if="ip.source === 'routing'"> Network and country are from public routing data.</span>
    </div>
  </div>
</template>

<style scoped>
.ip-kv { display: flex; justify-content: space-between; gap: 12px; padding: 4px 0; font-size: 13px; }
.ip-kv > span:first-child { color: rgba(var(--v-theme-on-surface), 0.6); flex: 0 0 auto; }
.ip-kv > span:last-child { text-align: end; min-width: 0; overflow-wrap: anywhere; }
.ip-mono { font-family: 'IBM Plex Mono', ui-monospace, monospace; }
</style>
