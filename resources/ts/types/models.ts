export interface Site {
  id: number
  name: string
  site_type?: 'hub' | 'branch'
  hub_site_id?: number | null
  hub_site_ids?: number[]
  address: string | null
  occupancy?: 'leased' | 'owned'
  lease_end_date?: string | null
  lease_notes?: string | null
  access_hours?: string | null
  lease_days_left?: number | null
  lease_status?: 'expired' | 'warning' | 'notice' | 'ok' | 'owned' | 'none'
  latitude: number | null
  longitude: number | null
  notes: string | null
  site_number?: string | null
  region?: string | null
  main_phone?: string | null
  fax?: string | null
  gm_name?: string | null
  gm_phone?: string | null
  gm_ext?: string | null
  om_name?: string | null
  om_phone?: string | null
  om_ext?: string | null
  sm_name?: string | null
  sm_phone?: string | null
  sm_ext?: string | null
  devices_count?: number
  circuits_count?: number
  created_at: string
  updated_at: string
}

export interface SiteOverviewDevice {
  id: number
  name: string
  ip_address: string | null
  vendor: string | null
  model: string | null
  os_version: string | null
  role: string | null
  status: string | null
  serial_number: string | null
  // Set when a post-recovery identity re-read found different hardware behind the IP.
  previous_serial_number?: string | null
  hardware_changed_at?: string | null
  cpu_pct: number | null
  mem_pct: number | null
  temperature_c: number | null
  uptime_seconds: number | null
  interfaces_total: number
  interfaces_down: number
  interfaces_alerting?: number
  active_alarms: number
}

export interface SiteOverviewCircuit {
  id: number
  isp_name: string | null
  circuit_id: string | null
  circuit_type: string | null
  monitored_ip: string | null
  status: string
  monitoring_enabled?: boolean
  ticket_number: string | null
  support_phone: string | null
  shared_from?: string | null
}

export interface SiteOverview {
  summary: {
    devices: number
    circuits: number
    circuits_down: number
    interfaces_down: number
    interfaces_alerting?: number
    active_alarms: number
    max_cpu: number | null
    max_temp: number | null
  }
  devices: SiteOverviewDevice[]
  circuits: SiteOverviewCircuit[]
}

export interface DashboardSiteHealth {
  id: number
  name: string
  latitude: number | null
  longitude: number | null
  device_count: number
  circuit_count: number
  active_alert_count: number
  /** Alerts at this site whose device is inside an active maintenance window. */
  maintenance_alert_count?: number
  health: 'good' | 'critical' | 'maintenance'
}

export interface DashboardAvailabilityRow {
  key: string
  type: 'circuit' | 'interface' | 'tunnel'
  name: string
  device_name: string | null
  status: 'up' | 'down'
  route: string
}

export interface DashboardTrafficPoint {
  at: string
  in: number
  out: number
}

export interface DashboardAlert {
  key: string
  type: 'circuit' | 'interface' | 'tunnel' | 'tunnel-quality' | 'next_hop' | 'alarm' | 'incident'
  /** DeviceAlarm id, present only on alerts backed by one — required for bulk clear. */
  alarm_ref?: number | null
  /**
   * The TunnelAlert row behind an SSH-derived tunnel entry. Separate from
   * alarm_ref because the two live in different tables and clear through
   * different endpoints.
   */
  tunnel_alert_ref?: number | null
  title: string
  subtitle: string
  detail: string
  severity: 'critical' | 'warning'
  started_at: string
  ticket_number?: string | null
  previous_ticket_number?: string | null
  support_phone?: string | null
  device_id: number | null
  device_name?: string | null
  /**
   * The device is inside an active maintenance window. The alarm is real and stays
   * listed — this only says it is expected, so the row is muted instead of red and
   * the figure it feeds is counted apart.
   */
  in_maintenance?: boolean
  /** Interface-alert only: the port, so the dashboard can deep-link to it on the device page. */
  if_name?: string | null
  interface_id?: number | null
  /** Interface-down reference: what was last connected to the port before it went dark. */
  last_neighbor?: string | null
  last_mac?: string | null
  /** Circuit / SD-WAN transport: current ISP ticket + field-dispatch ETA + where to set them. */
  isp_ticket?: string | null
  isp_ticket_url?: string | null
  dispatch_at?: string | null
  dispatch_end_at?: string | null
  dispatch_note?: string | null
  dispatch_url?: string | null
  /** Live signal for the alarm readout gauge (circuit alarms). */
  loss_pct?: number | null
  transport_reason?: string | null
  isp_name?: string | null
  circuit_code?: string | null
  /** The location the alert belongs to — a circuit id alone does not say where. */
  site_name?: string | null
  device_ip?: string | null
  event_id?: string | null
  alarm_db_id?: number | null
  acknowledged_at?: string | null
  acknowledged_by?: string | null
  circuit_id: number | null
  site_id?: number | null
  /** In-place NOC actions (ack / clear / mute) with ready URLs, same as the By-ISP view. */
  actions?: AlertActions | null
  // Correlated incident: the individual signals that make it up.
  member_count?: number
  members?: DashboardAlert[]
  /** A whole-site outage (multiple devices unreachable) vs a single-device incident. */
  is_site_outage?: boolean
  /** A circuit outage folded together with the appliance signals it caused. */
  is_circuit_outage?: boolean
  /** The outage's master MSTK (the earliest alarm's ticket) and the other alarms' tickets. */
  master_ticket?: string | null
  child_tickets?: string[]
  /** On a member: the master ticket it belongs to. */
  master_ticket_number?: string | null
}

export interface AlertAction { url: string, body?: Record<string, unknown>, label?: string, admin?: boolean }
export interface AlertActions { ack?: AlertAction | null, clear?: AlertAction | null, mute?: AlertAction | null }

export interface CircuitMetric {
  id: number
  circuit_id: number
  recorded_at: string
  response_time_ms: number | null
  loss_pct?: number | null
  created_at: string
  updated_at: string
}

export interface DeviceMetric {
  id: number
  device_id: number
  recorded_at: string
  response_time_ms: number | null
  created_at: string
  updated_at: string
}

export interface DeviceVlan {
  id: number
  device_id: number
  vlan_id: number
  name: string | null
  status: 'active' | 'inactive'
  last_seen_at: string | null
  created_at: string
  updated_at: string
}

export interface SnmpTrap {
  id: number
  device_id: number | null
  source_ip: string
  trap_oid: string | null
  message: string | null
  received_at: string
  created_at: string
  updated_at: string
}

export interface DashboardSummary {
  sites: DashboardSiteHealth[]
  availability: DashboardAvailabilityRow[]
  traffic: {
    in_total: number
    out_total: number
    discards_total: number
    // WAN-only: the fleet's actual edge ports, not every polled interface.
    wan_ports?: number
    scope?: 'wan'
    series: DashboardTrafficPoint[]
  }
  // 24 hourly points per KPI, oldest first — reconstructed from alert intervals.
  resolved_today?: {
    count: number
    rows: { site_name: string | null, title: string, kind: string, ended_at: string, duration_min: number | null, by: string | null }[]
  }
  trends?: {
    sites_impacted: number[]
    devices_down: number[]
    circuits_down: number[]
    tunnels_down: number[]
    interfaces_down: number[]
  }
  alerts: DashboardAlert[]
  contracts_expiring: DashboardContractExpiry[]
  counts: {
    sites: number
    devices: number
    circuits_down: number
    interfaces_down: number
    tunnels_down: number
  tunnels_degraded: number
    active_alarms: number
    /** Alarms held back from the figure above because their device is under maintenance. */
    alarms_maintenance?: number
    devices_maintenance?: number
    active_alerts: number
    /** Alerts of every kind on devices under maintenance — the companion to active_alerts. */
    alerts_maintenance?: number
    active_incidents?: number
    sites_impacted?: number
    devices_reachable?: number
    devices_unmeasured?: number
    circuits_total?: number
    circuits_up?: number
    circuits_unmeasured?: number
    circuits_maintenance?: number
    tunnels_total?: number
    interfaces_total?: number
    interfaces_suppressed?: number
  }
}

export interface DashboardContractExpiry {
  id: number
  circuit_id: string
  isp_name: string | null
  site_name: string | null
  contract_end_date: string | null
  days_to_expiry: number | null
  status: 'ok' | 'notice' | 'warning' | 'expired' | 'none'
}

/**
 * Provenance carried by anything the app reports about the network — the client half
 * of App\Support\Measurement. `measured: false` means the source did not confirm
 * this NOW; the values are the last reading, and `why` is the sentence to show.
 * Never paint an unmeasured value with an up/down tone.
 */
export interface Measured {
  measured?: boolean
  source?: 'snmp' | 'ssh' | 'icmp' | 'recorded' | 'inferred'
  as_of?: string | null
  why?: string | null
}

export interface Device {
  in_maintenance?: boolean
  maintenance_until?: string | null
  id: number
  site_id: number
  name: string
  /** Reachability: active device-unreachable alarm. Distinct from admin `status`. */
  is_down?: boolean
  ip_address: string
  next_hop_ip: string | null
  vendor: 'juniper' | 'silverpeak' | 'fortigate' | 'other'
  model: string
  os_version: string | null
  serial_number: string | null
  /** `host` = ICMP-only: pinged for reachability, never polled. */
  role: 'switch' | 'edgeconnect' | 'firewall' | 'host'
  ha_group?: string | null
  ha_role?: 'active' | 'standby' | null
  snmp_version: 'v2c' | 'v3' | null
  snmp_community: string | null
  snmp_v3_username: string | null
  snmp_v3_auth_key: string | null
  snmp_v3_priv_key: string | null
  ssh_username: string | null
  ssh_credential: string | null
  ssh_credential_id: number | null
  ssh_credential_name?: string | null
  status: 'active' | 'inactive'
  notes: string | null
  health?: DeviceHealth | null
  sensors?: DeviceSensor[]
  members?: DeviceMember[]
  created_at: string
  updated_at: string
}

export interface DeviceMember {
  member_id: number
  serial_number: string | null
  model: string | null
  role: string | null
  sw_version: string | null
  priority: number | null
  status: 'present' | 'missing'
  absent_since: string | null
}

export interface DeviceHealth {
  id: number
  device_id: number
  cpu_pct: number | null
  mem_pct: number | null
  mem_reclaimable_mb?: number | null
  swap_used_mb?: number | null
  temperature_c: number | null
  uptime_seconds: number | null
  polled_at: string | null
}

export interface DeviceSensor {
  id: number
  device_id: number
  name: string
  sensor_type: string
  value: number | null
  unit: string | null
  status: string
  last_seen_at: string | null
}

export interface DeviceHealthPoint {
  recorded_at: string
  cpu_pct: number | null
  mem_pct: number | null
  temperature_c: number | null
}

export interface ManagedUser {
  id: number
  name: string
  email: string
  role: 'super_admin' | 'admin' | 'analyst' | 'helpdesk' | 'viewer' | 'display'
  is_active: boolean
  mfa_required?: boolean
  can_check_email?: boolean
  can_use_next_ui?: boolean
  must_change_password?: boolean
  two_factor_enabled?: boolean
}

export interface IspProvider {
  id: number
  name: string
  support_phone: string | null
  ticket_url?: string | null
  account_rep_name: string | null
  account_rep_mobile: string | null
  account_rep_phone: string | null
  account_rep_email: string | null
  notes: string | null
  /** Hours between automatic ticket-status requests; null = off. */
  status_check_hours?: number | null
  circuits_count?: number
  circuits_down_count?: number
  created_at: string
  updated_at: string
}

export interface IspOverviewCircuit {
  id: number
  circuit_id: string
  circuit_type: string
  monitored_ip: string | null
  status: string
  ticket_number: string | null
}

export interface IspOverviewSite {
  site_id: number
  site_name: string
  circuits: IspOverviewCircuit[]
}

export interface TopologyNode {
  id: string
  type: 'cloud' | 'gw' | 'nexthop' | 'edge' | 'switch' | 'fw' | 'device' | 'cluster'
  label: string
  sub: string
  status: 'up' | 'warn' | 'down'
  col: number
  ip: string | null
  model: string | null
  role: string
  device_id?: number
  /** The device (or an HA member of it) is inside an active maintenance window. */
  in_maintenance?: boolean
  /** next-hop only: the appliance port this gateway is reached through. */
  interface?: string | null
  /**
   * next-hop only: load and counters for THAT port. Never the device roll-up — every
   * gateway on one appliance used to report the same discard total.
   */
  link?: Measured & {
    if_name: string | null
    speed_bps: number | null
    in_util_pct: number | null
    out_util_pct: number | null
    in_bps: number | null
    out_bps: number | null
    errors: number | null
    discards: number | null
    port_status: string
  }
  util?: number | null
  stats?: { util: number, errors: number, discards: number, ports_down: number, ports: number }
  count?: number
  members?: { id: string, label: string, status: 'up' | 'warn' | 'down', util: number | null }[]
  circuit_id?: number
  // Down by measurement, but the NOC already cleared the outage — drawn up so it
  // stops driving the site's incident, and labelled so it never reads plain healthy.
  cleared?: boolean | null
  cleared_note?: string | null
  support_phone?: string | null
  lec_name?: string | null
  lec_circuit_id?: string | null
  ha_role?: string | null
  tunnels?: string | null
  serial?: string | null
  health?: {
    cpu_pct: number | null
    mem_pct: number | null
    temperature_c: number | null
    uptime_seconds: number | null
    // False when the device stopped answering — the numbers are the last reading,
    // not a current one, and must not be painted as live.
  } & Measured | null
  ha?: boolean
  ha_members?: { name: string, role: string | null, status: 'up' | 'down' }[] | null
  tunnel_hubs?: ({ hub: string, total: number, down: number } & Measured)[]
  tunnels_stale?: boolean
  wan_paths?: { total: number, down: number, as_of: string, by_wan: { wan: string, total: number, down: number }[] } | null
  lldp_endpoints?: { port: string | null, name: string, type: string, remote_port: string | null, ip?: string | null }[]
  alarmed_interfaces?: { id: number, name: string, alert_id: number | null, ticket: string | null, acknowledged: boolean, since: string | null }[]
}

export interface TopologyEdge {
  from: string
  to: string
  label: string
  status: 'up' | 'warn' | 'down'
  root?: boolean
  overlay?: boolean
  // The link is the underlay the SD-WAN overlay rides. Styling only — it must
  // never change the geometry the way `overlay` does.
  carries_overlay?: boolean
  ha?: boolean
  lldp?: boolean
  stp_blocked?: boolean
  loss_pct?: number | null
  /** LLDP links: the port at each end, upstream end first. */
  from_port?: string | null
  to_port?: string | null
  /** LLDP links: the load of THIS link, read from one of its two ports. */
  link?: Measured & {
    if_name: string | null
    speed_bps: number | null
    in_util_pct: number | null
    out_util_pct: number | null
    in_bps: number | null
    out_bps: number | null
    errors: number | null
    discards: number | null
  }
}

export interface TopologyIncident {
  active: boolean
  summary: string
  symptoms: string[]
  root_type?: 'circuit' | 'edge' | 'access'
  root_label?: string
  circuit_id?: number
  device_id?: number
  support_phone?: string | null
  action?: string | null
  layers?: {
    circuit: { state: 'up' | 'down', label: string }
    next_hop: { state: 'up' | 'down', label: string }
    tunnels: { state: 'up' | 'degraded' | 'down', label: string }
    passing_traffic: boolean
  }
}

export interface Topology {
  site: { id: number, name: string, address: string | null }
  nodes: TopologyNode[]
  edges: TopologyEdge[]
  incident: TopologyIncident
}

export interface OrgTopologySite {
  id: number
  name: string
  address: string | null
  site_type?: 'hub' | 'branch'
  hub_site_id?: number | null
  hub_site_ids?: number[]
  hub_inferred?: boolean
  /** 'maint' = everything not up at this site is inside an active maintenance window. */
  state: 'up' | 'warn' | 'crit' | 'maint'
  chain: { cloud: boolean, gw: boolean, edge: boolean, switch: boolean }
  summary: string
  device_count: number
}

export interface IspProviderOverview {
  summary: {
    circuits: number
    circuits_down: number
    sites_served: number
    fiber: number
    cable: number
  }
  contact: {
    support_phone: string | null
    account_rep_name: string | null
    account_rep_mobile: string | null
    account_rep_phone: string | null
    account_rep_email: string | null
  }
  sites: IspOverviewSite[]
}

export interface CircuitOutage {
  down_since: string | null
  down_min: number
  hard_down_since: string | null
  hard_down_min: number
  escalated?: boolean
  primary: string | null
}

export interface CircuitBounce {
  flapping: boolean
  flaps: number
  window_h: number
  last_flap_at: string | null
}

export interface CircuitHistoryItem {
  key: string
  source: string
  title: string
  severity: 'critical' | 'warning'
  started_at: string
  ended_at: string | null
  duration_min: number
  ongoing: boolean
  ticket: string | null
}

export interface CircuitHistory {
  circuit: { id: number, circuit_id: string, isp_name: string, wan_interface: string | null, status: string }
  items: CircuitHistoryItem[]
  envelope: CircuitOutage
  bounce: CircuitBounce
}

export interface Circuit {
  id: number
  site_id: number
  isp_provider_id: number | null
  isp_provider?: IspProvider | null
  isp_name: string
  circuit_type: 'fiber' | 'cable' | 'lte'
  sla_target_pct?: number | null
  ip_assignment?: 'static' | 'dhcp'
  monitor_via?: 'icmp' | 'sdwan'
  wan_interface?: string | null
  ping_target?: string | null
  circuit_id: string
  account_number: string | null
  support_phone: string | null
  shared_site_ids?: number[]
  monitored_ip: string
  subnet: string | null
  gateway_ip?: string | null
  lec_name?: string | null
  lec_circuit_id?: string | null
  lec_support_phone?: string | null
  notes: string | null
  /** Current ISP ticket + field-dispatch ETA/note (circuit-level; shown on dashboard + wallboard). */
  watched_at?: string | null
  watch_note?: string | null
  watched_by_name?: string | null
  isp_ticket?: string | null
  /** What Lumen last reported on isp_ticket (verified NORA status reply), or null. */
  lumen_status?: import('@/components/LumenTicketStatus.vue').LumenStatus | null
  dispatch_at?: string | null
  dispatch_end_at?: string | null
  dispatch_note?: string | null
  // Contract accountability.
  install_date?: string | null
  contract_end_date?: string | null
  contract_term_months?: number | null
  contract_down_mbps?: number | null
  contract_up_mbps?: number | null
  /** Derived: ok | notice (≤60d) | warning (≤30d) | expired | none. */
  contract_status?: 'ok' | 'notice' | 'warning' | 'expired' | 'none'
  days_to_expiry?: number | null
  status: 'up' | 'down'
  last_loss_pct?: number | null
  /** Median loss over recent polls — drives the "degraded" status (spike-resistant). */
  sustained_loss_pct?: number | null
  /**
   * How OFTEN recent polls lost packets, and the worst of them. The median above
   * answers "how bad is this usually" and a flapping circuit has no usually.
   */
  loss_polls_pct?: number | null
  /**
   * Loss the appliance measured on traffic that actually crossed the circuit.
   * null = too little traffic to measure, which is NOT the same as clean.
   */
  transport_loss_pct?: number | null
  transport_sample_pkts?: number | null
  transport_measured_at?: string | null
  loss_peak_pct?: number | null
  /** When the current loss episode began — stamped by the poller at the crossing. */
  degraded_since?: string | null
  /** Whether loss seen from the NOC is the circuit's own: see Circuit::getLossStandingAttribute. */
  loss_standing?: 'pending' | 'refuted' | 'local' | 'confirmed' | 'direct' | null
  loss_verdict_at?: string | null
  /** Appliance IP-SLA/gateway alarm active on this WAN — transport failing even if the gateway ICMP still answers. */
  transport_degraded?: boolean
  transport_reason?: string | null
  /** True outage envelope: down since the earliest still-open signal (not the loudest alarm). */
  outage?: CircuitOutage | null
  /** Flapping state over a recent window. */
  bounce?: CircuitBounce | null
  monitoring_enabled?: boolean
  last_checked_at: string | null
  created_at: string
  updated_at: string
}

export interface CircuitRenewal {
  id: number
  circuit_id: number
  previous_end_date: string | null
  new_end_date: string
  term_months: number | null
  note: string | null
  renewed_by: number | null
  renewed_by_name?: string | null
  created_at: string
}

export interface CircuitAlert {
  id: number
  circuit_id: number
  started_at: string
  ended_at: string | null
  cause?: 'hard_down' | 'packet_loss' | null
  detected_loss_pct?: number | null
  ticket_number: string | null
  acknowledged_at?: string | null
  acknowledged_by?: number | null
  acknowledged_by_name?: string | null
  ack_note?: string | null
  cleared_by?: number | null
  cleared_by_name?: string | null
  clear_note?: string | null
  cleared_manually?: boolean
  dispatch_at?: string | null
  dispatch_end_at?: string | null
  dispatch_note?: string | null
  dispatch_by?: number | null
  dispatch_by_name?: string | null
  created_at: string
  updated_at: string
}

export interface DeviceInterface {
  id: number
  device_id: number
  if_index: number
  if_name: string
  status: 'up' | 'down'
  admin_status: 'up' | 'down'
  in_octets: number
  out_octets: number
  in_discards: number
  out_discards: number
  in_discards_delta: number
  out_discards_delta: number
  in_errors: number
  out_errors: number
  in_errors_delta: number
  out_errors_delta: number
  speed_bps: number
  in_util_pct: number
  out_util_pct: number
  last_polled_at: string | null
  alarm_suppressed?: boolean
  mac_addresses_count?: number
  alerts?: { id: number, ticket_number: string | null, started_at: string, acknowledged_at: string | null }[]
  device?: { id: number, name: string } | null
  created_at: string
  updated_at: string
  // Proactive health (computed by the API from stored signals).
  health?: 'clean' | 'errors' | 'congested' | 'flapping' | 'down' | 'admin_down' | 'muted'
  health_attention?: boolean
  errors_recent?: number
  discards_recent?: number
  peak_util_pct?: number
  flap_count?: number
  last_flap_at?: string | null
  last_error_at?: string | null
  last_discard_at?: string | null
  note?: string | null
  note_by?: string | null
  note_at?: string | null
  health_ack_at?: string | null
  health_ack_by?: string | null
  duplex?: 'full' | 'half' | 'unknown' | null
  prev_duplex?: string | null
  duplex_changed_at?: string | null
  prev_speed_bps?: number | null
  speed_changed_at?: string | null
}

export interface InterfaceAlert {
  id: number
  device_interface_id: number
  started_at: string
  ended_at: string | null
  created_at: string
  updated_at: string
  /** Workflow fields — present since the ack/clear workflow was added. */
  ticket_number?: string | null
  severity?: 'critical' | 'warning' | 'info'
  acknowledged_at?: string | null
  ack_note?: string | null
  clear_note?: string | null
  cleared_manually?: boolean
  /**
   * Eager-loaded on the device history endpoint. Note that the relation shares a
   * name with the foreign-key column and overwrites it in the payload, so these
   * arrive as objects rather than ids.
   */
  device_interface?: { id: number, if_name: string } | null
  acknowledged_by?: { id: number, name: string } | number | null
  cleared_by?: { id: number, name: string } | number | null
}

export interface DeviceAlarm {
  id: number
  device_id: number
  alarm_id: string
  description: string
  severity?: 'critical' | 'warning' | 'info'
  ticket_number?: string | null
  first_seen_at: string
  cleared_at: string | null
  acknowledged_at?: string | null
  acknowledged_by?: number | null
  acknowledged_by_name?: string | null
  ack_note?: string | null
  cleared_by?: number | null
  cleared_by_name?: string | null
  clear_note?: string | null
  cleared_manually?: boolean
  created_at: string
  updated_at: string
}

export interface Tunnel {
  id: number
  device_id: number
  tunnel_name: string
  status: 'up' | 'down'
  in_discards: number
  out_discards: number
  in_discards_delta: number
  out_discards_delta: number
  last_checked_at: string | null
  created_at: string
  updated_at: string
}

export interface TunnelAlert {
  id: number
  tunnel_id: number
  started_at: string
  ended_at: string | null
  created_at: string
  updated_at: string
}

export interface NextHopAlert {
  id: number
  device_id: number
  started_at: string
  ended_at: string | null
  created_at: string
  updated_at: string
}

export interface InterfaceMetric {
  id: number
  device_interface_id: number
  recorded_at: string
  status: 'up' | 'down'
  in_octets_delta: number
  out_octets_delta: number
  in_discards_delta: number
  out_discards_delta: number
  in_errors_delta?: number
  out_errors_delta?: number
}

export interface TunnelMetric {
  id: number
  tunnel_id: number
  recorded_at: string
  status: 'up' | 'down'
  in_discards_delta: number
  out_discards_delta: number
}

export interface SnmpCredential {
  id: number
  name: string
  snmp_version: 'v2c' | 'v3'
  has_community: boolean
  snmp_v3_username: string | null
  has_v3_auth_key: boolean
  has_v3_priv_key: boolean
  notes: string | null
  created_at: string
  updated_at: string
}

export interface DiscoveredDevice {
  id: number
  ip_address: string
  sys_name: string | null
  sys_descr: string | null
  sys_object_id: string | null
  vendor: string | null
  model: string | null
  serial_number: string | null
  suggested_role: string | null
  suggested_site_id: number | null
  suggested_site?: { id: number, name: string } | null
  matched_device_id: number | null
  matched_device?: { id: number, name: string } | null
  status: 'new' | 'existing' | 'imported' | 'ignored'
}

export interface DiscoveryScan {
  id: number
  name: string | null
  subnets: string[]
  snmp_credential_id: number
  status: 'pending' | 'running' | 'completed' | 'failed'
  hosts_total: number
  hosts_responded: number
  devices_found: number
  started_at: string | null
  finished_at: string | null
  error: string | null
  credential?: { id: number, name: string } | null
  new_count?: number
  imported_count?: number
  discovered_devices?: DiscoveredDevice[]
  created_at: string
  updated_at: string
}

export interface SshCredential {
  id: number
  name: string
  username: string
  has_password: boolean
  notes: string | null
  created_at: string
  updated_at: string
}

export interface NotificationChannel {
  id: number
  name: string
  type: 'email' | 'slack' | 'webhook'
  min_severity: 'info' | 'warning' | 'critical'
  enabled: boolean
  destination: string | null
  created_at: string
  updated_at: string
}

export interface MaintenanceWindow {
  id: number
  name: string
  starts_at: string
  ends_at: string
  site_id: number | null
  device_id: number | null
  site?: { id: number, name: string } | null
  device?: { id: number, name: string } | null
  reason: string | null
  created_at: string
  updated_at: string
}

export interface NotificationLog {
  id: number
  notification_channel_id: number | null
  channel?: { id: number, name: string, type: string } | null
  event: 'open' | 'resolved'
  severity: 'info' | 'warning' | 'critical'
  subject: string
  body: string | null
  status: 'sent' | 'failed' | 'suppressed'
  error: string | null
  created_at: string
}

export interface SyslogMessage {
  id: number
  device_id: number | null
  source_ip: string
  facility: number | null
  severity: number | null
  hostname: string | null
  message: string
  received_at: string
  device?: { id: number, name: string } | null
}



export interface ToolResult {
  tool: string
  target: string
  exit_code: number | null
  output: string
}

export interface AuditLogEntry {
  id: number
  user_id: number | null
  user_name: string | null
  method: string
  path: string
  status: number
  ip_address: string | null
  created_at: string
}

export interface SearchResult {
  type: 'device' | 'circuit' | 'site' | 'ticket' | 'alarm' | 'endpoint'
  label: string
  sub: string | null
  route: string
}

/** One hop of a circuit path probe. */
export interface PathHop {
  hop: number
  host: string | null
  ip: string | null
  sent: number
  loss_pct: number
  avg_ms: number | null
  best_ms: number | null
  worst_ms: number | null
  /**
   * The hop lost probes but everything behind it is clean — it is deprioritising ICMP
   * addressed to its own control plane, not dropping traffic. Set on read by the API.
   */
  rate_limited?: boolean
}

/**
 * A recorded hop-by-hop probe of a circuit's path. worst_hop is the first hop whose
 * loss persists to the target — a hop that drops probes while every later hop is
 * clean is a router declining to answer ICMP, not a path losing traffic.
 */
export interface CircuitPathProbe {
  id: number
  circuit_id: number
  target: string
  trigger: 'auto' | 'manual'
  tool: 'mtr' | 'traceroute'
  cycles: number
  hops: PathHop[]
  worst_hop: number | null
  worst_hop_host: string | null
  worst_hop_loss_pct: number | null
  end_loss_pct: number | null
  summary: string | null
  ran_by: string | null
  ran_at: string
}

/** A run of packet loss in a circuit's history. */
export interface LossEpisode {
  started_at: string
  ended_at: string | null
  ongoing: boolean
  polls: number
  lossy_polls: number
  lossy_pct: number
  peak_pct: number
  minutes: number
}
