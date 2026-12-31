export default [
  {
    title: 'Dashboard',
    to: { name: 'root' },
    icon: { icon: 'ri-home-smile-2-line' },
  },
  {
    title: 'Sites',
    to: { name: 'sites' },
    icon: { icon: 'ri-map-pin-line' },
  },
  {
    title: 'Topology',
    to: { name: 'topology' },
    icon: { icon: 'ri-share-line' },
  },
  {
    title: 'Devices',
    to: { name: 'devices' },
    icon: { icon: 'ri-router-line' },
  },
  {
    title: 'Circuits',
    to: { name: 'circuits' },
    icon: { icon: 'ri-signal-tower-line' },
  },
  {
    title: 'Flows',
    to: { name: 'flows' },
    icon: { icon: 'ri-flow-chart' },
  },
  {
    title: 'Trace',
    to: { name: 'trace' },
    icon: { icon: 'ri-route-line' },
  },
  {
    title: 'MAC Search',
    to: { name: 'mac-search' },
    icon: { icon: 'ri-fingerprint-line' },
  },
  {
    title: 'Unknown Devices',
    to: { name: 'endpoint-watch' },
    icon: { icon: 'ri-shield-user-line' },
  },
  {
    title: 'RMA Tracking',
    to: { name: 'rma' },
    icon: { icon: 'ri-exchange-box-line' },
  },
  {
    title: 'IPAM',
    to: { name: 'ipam' },
    icon: { icon: 'ri-router-line' },
  },
  {
    title: 'Alarms',
    to: { name: 'alarms' },
    icon: { icon: 'ri-alarm-warning-line' },
  },
  {
    title: 'Alarm Console',
    to: { name: 'alarm-console' },
    icon: { icon: 'ri-list-check-2' },
  },
  {
    title: 'ISP Providers',
    to: { name: 'isp-providers' },
    icon: { icon: 'ri-customer-service-2-line' },
  },
  {
    title: 'Email check',
    to: { name: 'email-check' },
    icon: { icon: 'ri-mail-check-line' },
    emailCheck: true,
  },
  {
    title: 'OSINT',
    to: { name: 'osint' },
    icon: { icon: 'ri-search-eye-line' },
    superAdmin: true,
  },
  {
    title: 'ISP Tasks',
    to: { name: 'isp-tasks' },
    icon: { icon: 'ri-task-line' },
    troubleshoot: true,
  },
  {
    title: 'NORA Mailbox',
    to: { name: 'nora-mailbox' },
    icon: { icon: 'ri-mail-open-line' },
    superAdmin: true,
  },
  {
    title: 'Vulnerabilities',
    to: { name: 'vulnerabilities' },
    icon: { icon: 'ri-shield-keyhole-line' },
  },
  {
    title: 'Anomalies',
    to: { name: 'anomalies' },
    icon: { icon: 'ri-pulse-line' },
  },
  {
    title: 'Discovery',
    to: { name: 'discovery' },
    adminOnly: true,
    icon: { icon: 'ri-radar-line' },
  },
  {
    title: 'SSH Credentials',
    to: { name: 'ssh-credentials' },
    adminOnly: true,
    icon: { icon: 'ri-key-2-line' },
  },
  {
    title: 'Syslog',
    to: { name: 'syslog' },
    icon: { icon: 'ri-file-list-3-line' },
  },
  {
    title: 'Reports',
    to: { name: 'reports' },
    icon: { icon: 'ri-bar-chart-box-line' },
  },
  {
    title: 'Wallboard',
    to: { name: 'wallboard' },
    icon: { icon: 'ri-tv-2-line' },
  },
  {
    title: 'Audit Log',
    to: { name: 'audit' },
    adminOnly: true,
    icon: { icon: 'ri-history-line' },
  },
  {
    title: 'Device Import',
    to: { name: 'device-import' },
    adminOnly: true,
    icon: { icon: 'ri-import-line' },
  },
  {
    title: 'Circuit Import',
    to: { name: 'circuit-import' },
    adminOnly: true,
    icon: { icon: 'ri-download-cloud-line' },
  },
  {
    title: 'Notifications',
    to: { name: 'notifications' },
    adminOnly: true,
    icon: { icon: 'ri-notification-3-line' },
  },
  {
    title: 'Users',
    to: { name: 'users' },
    adminOnly: true,
    icon: { icon: 'ri-team-line' },
  },
]
