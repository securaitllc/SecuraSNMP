// The top bar. Eight things an operator reaches for all day are top-level; the
// rest sit behind two menus so the bar reads at a glance at 1440px.
export default [
  { title: 'Dashboard', to: { name: 'root' } },
  { title: 'Sites', to: { name: 'sites' } },
  { title: 'Topology', to: { name: 'topology' } },
  { title: 'Devices', to: { name: 'devices' } },
  { title: 'Circuits', to: { name: 'circuits' } },
  {
    title: 'Alarms',
    children: [
      { title: 'Alarm log', to: { name: 'alarms' } },
      { title: 'Alarm console', to: { name: 'alarm-console' } },
    ],
  },
  { title: 'Flows', to: { name: 'flows' } },
  { title: 'Reports', to: { name: 'reports' } },
  {
    title: 'Tools',
    children: [
      { title: 'Trace', to: { name: 'trace' } },
      { title: 'MAC Search', to: { name: 'mac-search' } },
      { title: 'Unknown Devices', to: { name: 'endpoint-watch' } },
      { title: 'RMA Tracking', to: { name: 'rma' } },
      { title: 'IPAM', to: { name: 'ipam' } },
      { title: 'ISP Providers', to: { name: 'isp-providers' } },
      { title: 'Anomalies', to: { name: 'anomalies' } },
      { title: 'Vulnerabilities', to: { name: 'vulnerabilities' } },
      { title: 'Discovery', to: { name: 'discovery' }, adminOnly: true },
      { title: 'Syslog', to: { name: 'syslog' } },
      { title: 'Wallboard', to: { name: 'wallboard' } },
      { title: 'Email check', to: { name: 'email-check' }, emailCheck: true },
      { title: 'OSINT', to: { name: 'osint' }, superAdmin: true },
      { title: 'ISP Tasks', to: { name: 'isp-tasks' }, troubleshoot: true },
      { title: 'NORA Mailbox', to: { name: 'nora-mailbox' }, superAdmin: true },
    ],
  },
  {
    title: 'Admin',
    adminOnly: true,
    children: [
      { title: 'Users', to: { name: 'users' } },
      { title: 'Notifications', to: { name: 'notifications' } },
      { title: 'SSH Credentials', to: { name: 'ssh-credentials' } },
      { title: 'Device Import', to: { name: 'device-import' } },
      { title: 'Circuit Import', to: { name: 'circuit-import' } },
      { title: 'Audit Log', to: { name: 'audit' } },
    ],
  },
]
